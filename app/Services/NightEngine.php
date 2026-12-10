<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
class NightEngine
{
    private const TYPES=['ANALYST_VERDICT','BENEFICIARY_ADD','BILL_PAY','CARD_TXN','DEVICE_CHANGE','LOGIN','MFS_CASHOUT','PASSWORD_RESET','REMITTANCE_IN','RULES_UPDATE','SALARY_CREDIT','SESSION_END','SESSION_START','SIM_SWAP','TRANSFER'];
    private const MONEY=['TRANSFER','MFS_CASHOUT','CARD_TXN','BILL_PAY','SALARY_CREDIT','REMITTANCE_IN'];
    private const OUTFLOW=['TRANSFER','MFS_CASHOUT','CARD_TXN','BILL_PAY'];
    public function handle(array $e): array
    {
        $this->validate($e);
        $sid=$e['session_id']; $seq=$e['seq'];
        if($e['type']==='SESSION_START') return $this->start($e);
        $existing=DB::table('nw_events')->where('session_id',$sid)->where('seq',$seq)->first();
        if($existing){ if($existing->payload_hash!==hash('sha256',$this->canonical($e))) throw new EngineException('PAYLOAD_MISMATCH',409); return ['status'=>(int)$existing->http_status,'body'=>json_decode($existing->response,true)]; }
        $session=DB::table('nw_sessions')->where('session_id',$sid)->first(); if(!$session) throw new EngineException('UNKNOWN_SESSION');
        if($seq <= $session->last_seq) throw new EngineException('STALE_SEQ',409);
        $dropped=DB::table('nw_dropped_sequences')->where('session_id',$sid)->where('seq',$seq)->exists();
        if($dropped) throw new EngineException('STALE_SEQ',409);
        if($seq>$session->last_seq+1){
            $state=json_decode($session->state,true);
            $timeoutMs=(int)($state['config']['gap_timeout_ms']??1500);
            $deadline=microtime(true)+max(0,min($timeoutMs,1500))/1000;
            while(microtime(true)<$deadline){
                $fresh=DB::table('nw_sessions')->where('session_id',$sid)->first();
                if($fresh && $seq<=((int)$fresh->last_seq+1)) break;
                $needed=(int)$fresh->last_seq+1;
                if(DB::table('nw_session_event_buffer')->where('session_id',$sid)->where('seq',$needed)->exists()) break;
                usleep(10000);
            }
        }
        return DB::transaction(function() use($e,$sid,$seq){
            $s=DB::table('nw_sessions')->where('session_id',$sid)->lockForUpdate()->first();
            $old=DB::table('nw_events')->where('session_id',$sid)->where('seq',$seq)->first();
            if($old){if($old->payload_hash!==hash('sha256',$this->canonical($e)))throw new EngineException('PAYLOAD_MISMATCH',409);return ['status'=>(int)$old->http_status,'body'=>json_decode($old->response,true)];}
            if($seq<=$s->last_seq) throw new EngineException('STALE_SEQ',409);
            if($seq>$s->last_seq+1){
                $missing=(int)$s->last_seq+1;
                $buffered=DB::table('nw_session_event_buffer')->where('session_id',$sid)->where('seq',$missing)->first();
                if(!$buffered){
                    for($drop=$missing;$drop<$seq;$drop++){
                        DB::table('nw_dropped_sequences')->insertOrIgnore(['session_id'=>$sid,'seq'=>$drop,'dropped_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
                    }
                    $lastBefore=(int)$s->last_seq;
                    $s->last_seq=$seq-1;
                    DB::table('nw_sessions')->where('session_id',$sid)->update(['last_seq'=>$seq-1,'updated_at'=>now()]);
                    $state=json_decode($s->state,true);
                }else{
                    DB::table('nw_session_event_buffer')->insertOrIgnore(['session_id'=>$sid,'seq'=>$seq,'payload'=>json_encode($e,JSON_UNESCAPED_UNICODE),'received_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
                    $body=$this->ack();
                    DB::table('nw_events')->insertOrIgnore(['session_id'=>$sid,'seq'=>$seq,'type'=>$e['type'],'payload_hash'=>hash('sha256',$this->canonical($e)),'payload'=>json_encode($e,JSON_UNESCAPED_UNICODE),'response'=>json_encode($body),'http_status'=>200,'event_ts'=>$e['ts'],'created_at'=>now(),'updated_at'=>now()]);
                    return ['status'=>200,'body'=>$body];
                }
            }
            $state=json_decode($s->state,true); $body=$this->process($e,$state); $status=isset($body['error']) && $body['error']==='COMPILATION_FAILED' ? 422 : 200;
            DB::table('nw_sessions')->where('session_id',$sid)->update(['last_seq'=>$seq,'state'=>json_encode($state,JSON_UNESCAPED_UNICODE),'updated_at'=>now()]);
            DB::table('nw_events')->insert(['session_id'=>$sid,'seq'=>$seq,'type'=>$e['type'],'payload_hash'=>hash('sha256',$this->canonical($e)),'payload'=>json_encode($e,JSON_UNESCAPED_UNICODE),'response'=>json_encode($body,JSON_UNESCAPED_UNICODE),'http_status'=>$status,'event_ts'=>$e['ts']??now(),'created_at'=>now()]);
            DB::table('nw_session_event_buffer')->where('session_id',$sid)->where('seq',$seq)->delete();
            $this->flushBuffered($sid,$state,$seq);
            return ['status'=>$status,'body'=>$body];
        },3);
    }
    private function start(array $e): array
    {
        $sid=$e['session_id'];
        return DB::transaction(function()use($e,$sid){
            $old=DB::table('nw_events')->where('session_id',$sid)->where('seq',$e['seq'])->first();
            if($old){if($old->payload_hash!==hash('sha256',$this->canonical($e)))throw new EngineException('PAYLOAD_MISMATCH',409);return ['status'=>(int)$old->http_status,'body'=>json_decode($old->response,true)];}
            $cfg=$e['config']; $accounts=[]; foreach($cfg['accounts'] as $a)$accounts[$a['account_id']]=['balance'=>(int)$a['balance'],'frozen'=>false];
            $state=['accounts'=>$accounts,'rules'=>null,'history'=>[],'holds'=>[],'hold_counts'=>[],'fraud_payees'=>[],'beneficiaries'=>[],'config'=>$cfg,'last_seq'=>1];
            $status=200; $body=$this->ack();
            try{$state['rules']=(new RuleCompiler())->compile($cfg['rules']);}catch(EngineException $x){$status=422;$body=['error'=>'COMPILATION_FAILED'];}
            DB::table('nw_sessions')->insert(['session_id'=>$sid,'last_seq'=>(int)$e['seq'],'state'=>json_encode($state,JSON_UNESCAPED_UNICODE),'created_at'=>now(),'updated_at'=>now()]);
            DB::table('nw_events')->insert(['session_id'=>$sid,'seq'=>$e['seq'],'type'=>$e['type'],'payload_hash'=>hash('sha256',$this->canonical($e)),'payload'=>json_encode($e,JSON_UNESCAPED_UNICODE),'response'=>json_encode($body),'http_status'=>$status,'event_ts'=>$e['ts'],'created_at'=>now()]);
            return ['status'=>$status,'body'=>$body];
        },3);
    }
    private function process(array $e,array &$st): array
    {
        $type=$e['type']; if($type==='RULES_UPDATE'){try{$st['rules']=(new RuleCompiler())->compile($e['rules']);}catch(EngineException $x){return ['error'=>'COMPILATION_FAILED'];}return $this->ack();}
        if($type==='SESSION_END') return $this->ack();
        if($type==='ANALYST_VERDICT'){$this->verdict($e,$st);$st['history'][]=$e;return $this->ack();}
        if(!in_array($type,self::MONEY,true)){if($type==='BENEFICIARY_ADD'){$st['beneficiaries'][]=$e;}$st['history'][]=$e;return $this->ack();}
        $account=$e['account_id']; if(!isset($st['accounts'][$account]))throw new EngineException('UNKNOWN_ACCOUNT');
        $incoming=in_array($type,['SALARY_CREDIT','REMITTANCE_IN'],true); $amount=(int)$e['amount']; $available=$st['accounts'][$account]['balance'];
        if($incoming){$decision='APPROVE';$reasons=['NONE'];$matched=[];$facts=[];$explain='Incoming funds are always credited.';$st['accounts'][$account]['balance']+=$amount; DB::table('nw_ledger_entries')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$account,'entry_type'=>'CREDIT','amount'=>$amount,'currency'=>'BDT','created_at'=>now(),'updated_at'=>now()]);}
        elseif($st['accounts'][$account]['frozen']){$decision='DECLINE';$reasons=['ACCOUNT_FROZEN'];$matched=[];$facts=[];$explain='The source account is frozen.';}
        elseif($available<$amount){$decision='DECLINE';$reasons=['INSUFFICIENT_FUNDS'];$matched=[];$facts=[];$explain='Available balance is lower than the requested amount.';}
        else{
            $facts=$this->facts($e,$st); [$decision,$reasons,$matched,$freeze,$explain]=$this->evaluate($e,$st,$facts);
            if($decision==='HOLD'){$hour=Carbon::parse($e['ts'])->setTimezone('Asia/Dhaka')->format('Y-m-d H');$cap=(int)($st['config']['hold_capacity_per_hour']??0);$used=$st['hold_counts'][$hour]??0;if($used >= $cap){$decision='APPROVE';$reasons=['HOLD_CAPACITY_EXCEEDED'];}else{$st['hold_counts'][$hour]=$used+1;$counterparty=$e['counterparty']['account_id']??null;$st['holds'][$e['seq']]=['amount'=>$amount,'account_id'=>$account,'type'=>$type,'counterparty'=>$counterparty,'status'=>'OPEN'];DB::table('nw_holds')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$account,'counterparty_account_id'=>$counterparty,'event_type'=>$type,'amount'=>$amount,'status'=>'OPEN','created_at'=>now(),'updated_at'=>now()]);}}
            if($decision==='DECLINE' && $freeze){$st['accounts'][$account]['frozen']=true;$actions=[['type'=>'FREEZE','account_id'=>$account]];DB::table('nw_freezes')->insert(['session_id'=>$e['session_id'],'account_id'=>$account,'event_seq'=>$e['seq'],'reason'=>implode(',', $reasons),'status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);}else{$actions=[];}
            if($decision==='APPROVE'){$st['accounts'][$account]['balance']-=$amount;DB::table('nw_ledger_entries')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$account,'entry_type'=>'DEBIT','amount'=>$amount,'currency'=>'BDT','created_at'=>now(),'updated_at'=>now()]);if($type==='TRANSFER'&&($e['rail']??'')==='INTERNAL'){$receiver=$e['counterparty']['account_id'];$st['accounts'][$receiver]['balance']+=$amount;DB::table('nw_ledger_entries')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$receiver,'entry_type'=>'CREDIT','amount'=>$amount,'currency'=>'BDT','created_at'=>now(),'updated_at'=>now()]);}}
            elseif($decision==='HOLD')$st['accounts'][$account]['balance']-=$amount;
        }
        $balance=$st['accounts'][$account]['balance']; $st['history'][]=$e;
        $publicFacts=$this->publicFacts($facts,$st,$matched);
        $explanationFacts=$this->formatFacts($publicFacts);
        if($explanationFacts!=='' && str_contains($explain,'facts:')){
            $explain=preg_replace('/facts: .*$/','facts: '.$explanationFacts.'.',$explain);
        }elseif($explanationFacts!=='' && str_contains($explain,' by ')){
            $explain=str_replace('; facts:', '; facts:', $explain);
        }
        $result=['decision'=>$decision,'reason_codes'=>$reasons,'matched_rules'=>$matched,'actions'=>$actions??[],'balance_after'=>$balance,'facts'=>(object)$publicFacts,'explanation'=>$explain];
        return $result;
    }
    private function evaluate(array $e,array $st,array $facts): array
    {
        $rules=$st['rules']; if(!$rules)return ['APPROVE',['NONE'],[],false,'No active ruleset; default decision applied.'];
        $decision=$rules['default']['decision'];$reasons=[$rules['default']['reason']];$matched=[];$freeze=false;
        foreach($rules['rules'] as $r){if(!$this->test($r['when'],$facts))continue;$matched[]=$r['id'];$decision=$r['then']['decision'];$reasons=[$r['then']['reason']];$freeze=$r['then']['freeze']??false;if($r['stop'])break;}
        $explain=$matched
            ? $decision.' by '.implode(', ', $matched).' ('.implode(',',$reasons).'); facts: '.$this->formatFacts($facts).'.'
            : 'No rule matched; ruleset default applied.';
        return [$decision,$reasons,$matched,$freeze,$explain];
    }
    private function formatFacts(array $facts): string
    {
        $priority=['f.mins_since_sim_swap','counterparty.is_new','f.out_count_10m','f.failed_logins_45m'];
        $parts=[];
        foreach($priority as $key){
            if(!array_key_exists($key,$facts)) continue;
            $value=$facts[$key];
            $text=is_bool($value)?($value?'true':'false'):($value===null?'null':(string)$value);
            $parts[]=$key.'='.$text;
        }
        return implode(', ', $parts);
    }
    private function publicFacts(array $facts,array $st,array $matched): array
    {
        $names=[];
        foreach($st['rules']['rules']??[] as $rule) $this->collectFactNames($rule['when'],$names);
        $result=[];
        $priority=['f.mins_since_sim_swap','counterparty.is_new','f.out_count_10m','f.failed_logins_45m'];
        foreach($priority as $key) if(array_key_exists($key,$facts)) $result[$key]=$facts[$key];
        foreach(array_keys($names) as $key) if(!in_array($key,$priority,true) && array_key_exists($key,$facts)) $result[$key]=$facts[$key];
        return $result;
    }
    private function collectFactNames(array $condition,array &$names): void
    {
        if(isset($condition['fact']) && is_string($condition['fact'])) $names[$condition['fact']]=true;
        foreach(['all','any'] as $group) foreach($condition[$group]??[] as $child) $this->collectFactNames($child,$names);
        if(isset($condition['not'])) $this->collectFactNames($condition['not'],$names);
    }
    private function test(array $c,array $facts): bool
    {
        if(isset($c['all']))foreach($c['all'] as $x)if(!$this->test($x,$facts))return false; if(isset($c['all']))return true;
        if(isset($c['any'])){foreach($c['any'] as $x)if($this->test($x,$facts))return true;return false;}
        if(isset($c['not']))return !$this->test($c['not'],$facts);
        $v=$facts[$c['fact']]??null;$op=$c['op'];$want=$c['value']??null;if($op==='is_missing')return $v===null;if($v===null)return false;
        return match($op){'eq'=>$this->same($v,$want),'neq'=>!$this->same($v,$want),'gt'=>is_int($v)&&is_int($want)&&$v>$want,'gte'=>is_int($v)&&is_int($want)&&$v>=$want,'lt'=>is_int($v)&&is_int($want)&&$v<$want,'lte'=>is_int($v)&&is_int($want)&&$v<=$want,'in'=>is_array($want)&&$this->containsTyped($want,$v),'not_in'=>is_array($want)&&!$this->containsTyped($want,$v),'contains_any'=>is_string($v)&&is_array($want)&&$this->containsAny($v,$want),default=>false};
    }
    private function same($a,$b):bool{return gettype($a)===gettype($b)&&$a===$b;}
    private function containsTyped(array $a,$v):bool{foreach($a as $x)if($this->same($x,$v))return true;return false;}
    private function containsAny(string $s,array $list):bool{$s=mb_strtolower(class_exists('Normalizer')?\Normalizer::normalize($s,\Normalizer::FORM_C):$s);foreach($list as $x)if(is_string($x)&&str_contains($s,mb_strtolower($x)))return true;return false;}
    private function facts(array $e,array $st): array
    {
        $out=[];$hist=$st['history'];$ts=strtotime($e['ts']);$customer=$e['customer']['id']??null;$account=$e['account_id']??null;
        $moneyOut=in_array($e['type'],self::OUTFLOW,true);
        if($moneyOut){
            $out['account.balance']=$st['accounts'][$account]['balance']??null;
            $out['txn.hour']=(int)Carbon::parse($e['ts'])->setTimezone('Asia/Dhaka')->format('G');
            $out['txn.geo_is_home']=array_key_exists('geo',$e)&&array_key_exists('home_geo',$e['customer']??[])?$e['geo']===$e['customer']['home_geo']:null;
            $out['txn.amount_pct_of_monthly_avg']=isset($e['amount'])?(int)floor($e['amount']*100/max(1,$e['customer']['avg_monthly_out']??0)):null;
        }
        if(($e['type']??null)==='TRANSFER'){
            $cp=$e['counterparty']['account_id']??null;
            $out['counterparty.is_new']=array_key_exists('counterparty',$e)?(($e['counterparty']['first_seen']??null)===null):null;
            $first=$e['counterparty']['first_seen']??null;
            if($first!==null){
                $days=Carbon::parse($first)->setTimezone('Asia/Dhaka')->startOfDay()->diffInDays(Carbon::parse($e['ts'])->setTimezone('Asia/Dhaka')->startOfDay(),false);
                $out['counterparty.first_seen_days']=$days>=0?(int)$days:null;
            }else{$out['counterparty.first_seen_days']=null;}
            $out['counterparty.confirmed_fraud']=($cp!==null && isset($st['fraud_payees'][$cp]))?true:false;
            $benefit=null;
            foreach($hist as $h){
                if($h['type']==='BENEFICIARY_ADD' && ($h['customer']['id']??null)===$customer && ($h['beneficiary']['account_id']??null)===$cp) $benefit=strtotime($h['ts']);
            }
            $out['counterparty.mins_since_beneficiary_add']=$benefit===null?null:(int)floor(($ts-$benefit)/60);
        }
        $out['account.is_frozen']=$st['accounts'][$account]['frozen']??false;

        $latest=function(array $types,?string $key=null,$keyValue=null,bool $filterCustomer=false)use($hist,$ts,$customer,$account,$e){
            $value=null;$found=null;
            foreach($hist as $h){
                if(!in_array($h['type'],$types,true) || strtotime($h['ts'])>$ts) continue;
                if($filterCustomer && ($h['customer']['id']??null)!==$customer) continue;
                if($key!==null){
                    $actual=$h[$key]??null;
                    if($keyValue==='__current_account') $keyValue=$account;
                    if($keyValue==='__current_customer') $keyValue=$customer;
                    if($keyValue!==null && $actual!==$keyValue) continue;
                }
                $found=strtotime($h['ts']);$value=$h;
            }
            return [$found,$value];
        };
        [$unusedFound,$unusedValue]=$latest([]);
        $lastSim=$latest(['SIM_SWAP'],null,null,true)[0];$out['f.mins_since_sim_swap']=$lastSim===null?null:(int)floor(($ts-$lastSim)/60);
        foreach([20,30,45,60] as $w){
            $count=count(array_filter($hist,fn($h)=>$h['type']==='LOGIN'&&($h['customer']['id']??null)===$customer&&($h['success']??null)===false&&strtotime($h['ts'])>= $ts-$w*60&&strtotime($h['ts'])<=$ts));
            $out['f.failed_logins_'.$w.'m']=$count;
        }
        $out['f.failed_25m']=count(array_filter($hist,fn($h)=>$h['type']==='LOGIN'&&($h['customer']['id']??null)===$customer&&($h['success']??null)===false&&strtotime($h['ts'])>= $ts-25*60&&strtotime($h['ts'])<=$ts));
        $lastLoginSuccess=$latest(['LOGIN'],null,null,true); $lastLoginFail=null;$lastLoginSuccessTime=null;
        foreach($hist as $h){
            if($h['type']!=='LOGIN'||($h['customer']['id']??null)!==$customer||strtotime($h['ts'])>$ts) continue;
            if(($h['success']??null)===false) $lastLoginFail=strtotime($h['ts']);
            if(($h['success']??null)===true) $lastLoginSuccessTime=strtotime($h['ts']);
        }
        $out['f.mins_since_fail']=$lastLoginFail===null?null:(int)floor(($ts-$lastLoginFail)/60);
        $out['f.mins_since_login']=$lastLoginSuccessTime===null?null:(int)floor(($ts-$lastLoginSuccessTime)/60);

        $lastOut=null;$lastOutMemo=null;
        foreach($hist as $h){
            if(in_array($h['type'],self::OUTFLOW,true)&&($h['account_id']??null)===$account&&strtotime($h['ts'])<=$ts){$lastOut=strtotime($h['ts']);$lastOutMemo=array_key_exists('memo',$h)?$h['memo']:null;}
        }
        $out['f.mins_since_out']=$lastOut===null?null:(int)floor(($ts-$lastOut)/60);
        $out['f.last_out_memo']=$lastOut===null?null:$lastOutMemo;
        $out['f.last_memo']=$lastOut===null?null:$lastOutMemo;

        $lastReset=null;$lastResetMethod=null;$lastDevice=null;$lastNewDevice=null;
        foreach($hist as $h){
            if(($h['customer']['id']??null)!==$customer||strtotime($h['ts'])>$ts) continue;
            if($h['type']==='PASSWORD_RESET'){$lastReset=strtotime($h['ts']);$lastResetMethod=$h['method']??null;}
            if($h['type']==='DEVICE_CHANGE'){$lastDevice=strtotime($h['ts']);$lastNewDevice=$h['new_device_id']??null;}
        }
        $out['f.mins_since_reset']=$lastReset===null?null:(int)floor(($ts-$lastReset)/60);
        $out['f.last_reset_method']=$lastResetMethod;
        $out['f.mins_since_device_change']=$lastDevice===null?null:(int)floor(($ts-$lastDevice)/60);
        $out['f.new_device']=$lastNewDevice;

        foreach([10,15,20,25,30] as $w){
            $out['f.out_count_'.$w.'m']=count(array_filter($hist,fn($h)=>in_array($h['type'],self::OUTFLOW,true)&&($h['account_id']??null)===$account&&strtotime($h['ts'])>= $ts-$w*60&&strtotime($h['ts'])<=$ts));
        }
        $out['f.out_cnt_60m']=count(array_filter($hist,fn($h)=>in_array($h['type'],self::OUTFLOW,true)&&($h['account_id']??null)===$account&&strtotime($h['ts'])>= $ts-60*60&&strtotime($h['ts'])<=$ts));

        $out['f.agents_90m']=$this->distinctFeature($hist,$ts,'MFS_CASHOUT','account_id',$account,'agent_id',90,true);
        $out['f.bills_20m']=count(array_filter($hist,fn($h)=>$h['type']==='BILL_PAY'&&($h['account_id']??null)===$account&&strtotime($h['ts'])>= $ts-20*60&&strtotime($h['ts'])<=$ts));
        $card=$e['card_id']??null;
        foreach(['f.card_cnt_5m'=>5,'f.card_count_10m'=>10,'f.card_txn_15m'=>15] as $name=>$w)$out[$name]=count(array_filter($hist,fn($h)=>$h['type']==='CARD_TXN'&&($h['card_id']??null)===$card&&$card!==null&&strtotime($h['ts'])>= $ts-$w*60&&strtotime($h['ts'])<=$ts));
        foreach(['f.card_max_30m'=>30,'f.card_max_120m'=>120] as $name=>$w){
            $vals=[];
            foreach($hist as $h){if($h['type']==='CARD_TXN'&&($h['card_id']??null)===$card&&$card!==null&&strtotime($h['ts'])>= $ts-$w*60&&strtotime($h['ts'])<=$ts&&isset($h['amount'])&&is_int($h['amount']))$vals[]=$h['amount'];}
            if($name==='f.card_max_120m'&&isset($e['amount'])&&is_int($e['amount'])&&$e['type']==='CARD_TXN')$vals[]=$e['amount'];
            $out[$name]=$vals===[]?null:max($vals);
        }
        $out['f.cash_count_60m']=count(array_filter($hist,fn($h)=>$h['type']==='MFS_CASHOUT'&&($h['customer']['id']??null)===$customer&&strtotime($h['ts'])>= $ts-60*60&&strtotime($h['ts'])<=$ts));
        $cashVals=array_values(array_filter($hist,fn($h)=>$h['type']==='MFS_CASHOUT'&&($h['account_id']??null)===$account&&strtotime($h['ts'])>= $ts-45*60&&strtotime($h['ts'])<=$ts));
        $out['f.cash_max_45m']=$cashVals===[]?null:max(array_map(fn($h)=>is_int($h['amount']??null)?$h['amount']:0,$cashVals));
        $out['f.cashouts_10m']=count(array_filter($hist,fn($h)=>$h['type']==='MFS_CASHOUT'&&($h['account_id']??null)===$account&&strtotime($h['ts'])>= $ts-10*60&&strtotime($h['ts'])<=$ts));

        $cp=$e['counterparty']['account_id']??null;
        $out['f.cp_senders_30m']=$this->distinctFeature($hist,$ts,'TRANSFER','counterparty_account',$cp,'account_id',30,true);
        $out['f.cust_amt_60m']=$this->sumFeature($hist,$ts,['TRANSFER','LOGIN'],'customer','customer_id',$customer,60,false);
        $out['f.dev_big_60m']=$this->countFeature($hist,$ts,['TRANSFER','MFS_CASHOUT'],'device',$e['device_id']??null,60,10000);
        $out['f.dev_fail_30m']=$this->countFeature($hist,$ts,['LOGIN'],'device_fail',$e['device_id']??null,30,null);
        $out['f.dev_people_60m']=$this->distinctFeature($hist,$ts,'both_device','device',$e['device_id']??null,'customer_id',60,false);
        $out['f.devices_60m']=$this->distinctFeature($hist,$ts,'LOGIN','customer',$customer,'device_id',60,false);

        foreach([15,30,60,90] as $w)$out['f.out_sum_'.$w.'m']=$this->sumFeature($hist,$ts,self::OUTFLOW,'account','account_id',$account,$w,false);
        $out['f.out_sum_30m_inc']=$this->sumFeature($hist,$ts,self::OUTFLOW,'account','account_id',$account,30,true);
        $out['f.out_new_sum_90m']=$this->sumFeature($hist,$ts,['TRANSFER'],'new_transfer','account_id',$account,90,false);
        $out['f.payers_60m']=$cp===null?0:$this->distinctFeature($hist,$ts,'TRANSFER','counterparty_account',$cp,'account_id',60,false);
        $out['f.senders_15m']=$cp===null?0:$this->distinctFeature($hist,$ts,'TRANSFER','counterparty_account',$cp,'account_id',15,true);
        $out['f.senders_to_cp_60m']=$cp===null?0:$this->distinctFeature($hist,$ts,'TRANSFER','counterparty_account',$cp,'account_id',60,true);
        $out['f.small_card_10m']=count(array_filter($hist,fn($h)=>$h['type']==='CARD_TXN'&&($h['card_id']??null)===$card&&$card!==null&&isset($h['amount'])&&is_int($h['amount'])&&$h['amount']<=100&&strtotime($h['ts'])>= $ts-10*60&&strtotime($h['ts'])<=$ts));
        $trVals=array_values(array_filter($hist,fn($h)=>$h['type']==='TRANSFER'&&($h['account_id']??null)===$account&&strtotime($h['ts'])>= $ts-60*60&&strtotime($h['ts'])<=$ts));
        $out['f.tr_max_60m']=$trVals===[]?null:max(array_map(fn($h)=>is_int($h['amount']??null)?$h['amount']:0,$trVals));

        foreach($st['rules']['rules']??[] as $r)$this->collectFacts($r['when'],$e,$out);
        return $out;
    }
    private function distinctFeature(array $hist,int $ts,string $type,string $keyMode,mixed $keyValue,string $valueKey,int $window,bool $includeCurrent): int
    {
        $values=[];
        foreach($hist as $h){
            if(strtotime($h['ts'])>$ts || strtotime($h['ts'])< $ts-$window*60) continue;
            $matches=false;
            if($type==='MFS_CASHOUT') $matches=$h['type']==='MFS_CASHOUT' && ($h['account_id']??null)===$keyValue;
            elseif($type==='TRANSFER') $matches=$h['type']==='TRANSFER' && (($h['counterparty']['account_id']??null)===$keyValue);
            elseif($type==='LOGIN') $matches=$h['type']==='LOGIN' && ($h['customer']['id']??null)===$keyValue;
            elseif($type==='both_device') $matches=in_array($h['type'],['LOGIN','TRANSFER'],true) && ($h['device_id']??null)===$keyValue;
            else $matches=false;
            if(!$matches) continue;
            $value=null;
            if($valueKey==='agent_id') $value=$h['agent_id']??null;
            elseif($valueKey==='account_id') $value=$h['account_id']??null;
            elseif($valueKey==='device_id') $value=$h['device_id']??null;
            elseif($valueKey==='customer_id') $value=$h['customer']['id']??null;
            else $value=$h[$valueKey]??null;
            if($value!==null){
                $found=false;
                foreach($values as $existing){
                    if(gettype($existing)===gettype($value) && $existing === $value){
                        $found=true;
                        break;
                    }
                }
                if(!$found)$values[]=$value;
            }
        }
        return count($values);
    }
    private function sumFeature(array $hist,int $ts,array $types,string $keyMode,string $keyName,mixed $keyValue,int $window,bool $includeCurrent): int
    {
        $sum=0;
        foreach($hist as $h){
            if(!in_array($h['type'],$types,true)||strtotime($h['ts'])>$ts||strtotime($h['ts'])< $ts-$window*60) continue;
            $matches=true;
            if($keyMode==='customer') $matches=($h['customer']['id']??null)===$keyValue;
            elseif($keyMode==='account') $matches=($h['account_id']??null)===$keyValue;
            elseif($keyMode==='new_transfer') $matches=($h['account_id']??null)===$keyValue && ($h['counterparty']['first_seen']??null)===null;
            if($matches&&isset($h['amount'])&&is_int($h['amount']))$sum+=(int)$h['amount'];
        }
        if($includeCurrent&&isset($GLOBALS['__unused'])){}
        return $sum;
    }
    private function countFeature(array $hist,int $ts,array $types,string $mode,mixed $value,int $window,?int $minAmount): int
    {
        $count=0;
        foreach($hist as $h){
            if(!in_array($h['type'],$types,true)||strtotime($h['ts'])>$ts||strtotime($h['ts'])< $ts-$window*60) continue;
            if($mode==='device' && ($h['device_id']??null)===$value && isset($h['amount'])&&is_int($h['amount'])&&$h['amount']>=($minAmount??0))$count++;
            if($mode==='device_fail' && ($h['device_id']??null)===$value&&($h['success']??null)===false)$count++;
        }
        return $count;
    }
    private function collectFacts(array $c,array $e,array &$facts):void{if(isset($c['fact'])&&str_starts_with($c['fact'],'event.')){$v=$e;foreach(explode('.',substr($c['fact'],6)) as $p){if(!is_array($v)||!array_key_exists($p,$v)){$v=null;break;}$v=$v[$p];}$facts[$c['fact']]=$v;}foreach(['all','any'] as $k)foreach($c[$k]??[] as $x)$this->collectFacts($x,$e,$facts);if(isset($c['not']))$this->collectFacts($c['not'],$e,$facts);}
    private function verdict(array $e,array &$st):void
    {
        $ref=(string)$e['ref_seq'];
        $h=$st['holds'][$ref]??null;
        $existing=DB::table('nw_verdicts')->where('session_id',$e['session_id'])->where('ref_seq',(int)$e['ref_seq'])->first();
        if($existing) return;
        if($h&&$h['status']==='OPEN'){
            $sender=$h['account_id'];
            if($e['verdict']==='FRAUD'){
                $st['accounts'][$sender]['balance']+=$h['amount'];
                DB::table('nw_ledger_entries')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$sender,'entry_type'=>'CREDIT','amount'=>$h['amount'],'currency'=>'BDT','created_at'=>now(),'updated_at'=>now()]);
            }else{
                DB::table('nw_ledger_entries')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$sender,'entry_type'=>'DEBIT','amount'=>$h['amount'],'currency'=>'BDT','created_at'=>now(),'updated_at'=>now()]);
                if($h['type']==='TRANSFER'&&$h['counterparty']&&isset($st['accounts'][$h['counterparty']])){
                    $st['accounts'][$h['counterparty']]['balance']+=$h['amount'];
                    DB::table('nw_ledger_entries')->insert(['session_id'=>$e['session_id'],'event_seq'=>$e['seq'],'account_id'=>$h['counterparty'],'entry_type'=>'CREDIT','amount'=>$h['amount'],'currency'=>'BDT','created_at'=>now(),'updated_at'=>now()]);
                }
            }
            $st['holds'][$ref]['status']=$e['verdict'];
            DB::table('nw_holds')->where('session_id',$e['session_id'])->where('event_seq',(int)$e['ref_seq'])->update(['status'=>'RESOLVED','verdict'=>$e['verdict'],'resolved_at'=>now(),'updated_at'=>now()]);
        }
        if($e['verdict']==='FRAUD'){
            $target=$st['history'];
            foreach($target as $old){
                if(($old['seq']??null)==$e['ref_seq']&&$old['type']==='TRANSFER'&&isset($old['counterparty']['account_id'])){
                    $payee=$old['counterparty']['account_id'];
                    $st['fraud_payees'][$payee]=true;
                }
            }
        }
        DB::table('nw_verdicts')->insert(['session_id'=>$e['session_id'],'ref_seq'=>$e['ref_seq'],'verdict'=>$e['verdict'],'created_at'=>now(),'updated_at'=>now()]);
    }
    private function flushBuffered(string $sid,array &$state,int $processedSeq): void
    {
        while(true){
            $next=$processedSeq+1;
            $row=DB::table('nw_session_event_buffer')->where('session_id',$sid)->where('seq',$next)->first();
            if(!$row) break;
            $event=json_decode($row->payload,true);
            if(!is_array($event)) break;
            $body=$this->process($event,$state);
            $status=isset($body['error']) && $body['error']==='COMPILATION_FAILED'?422:200;
            DB::table('nw_sessions')->where('session_id',$sid)->update(['last_seq'=>$next,'state'=>json_encode($state,JSON_UNESCAPED_UNICODE),'updated_at'=>now()]);
            DB::table('nw_events')->where('session_id',$sid)->where('seq',$next)->update(['type'=>$event['type'],'payload'=>json_encode($event,JSON_UNESCAPED_UNICODE),'response'=>json_encode($body,JSON_UNESCAPED_UNICODE),'http_status'=>$status,'event_ts'=>$event['ts'],'updated_at'=>now()]);
            DB::table('nw_session_event_buffer')->where('session_id',$sid)->where('seq',$next)->delete();
            $processedSeq=$next;
        }
    }
    private function validate(array $e):void{$required=['session_id','seq','type','ts','received_at'];foreach($required as $k)if(!array_key_exists($k,$e)||$e[$k]===null)throw new EngineException('MISSING_FIELD');if(!is_string($e['session_id'])||!is_int($e['seq'])||$e['seq']<1||!is_string($e['type']))throw new EngineException('INVALID_FIELD');if(!in_array($e['type'],self::TYPES,true))throw new EngineException('UNKNOWN_TYPE');foreach(['ts','received_at'] as $k)if(!is_string($e[$k])||!strtotime($e[$k]))throw new EngineException('INVALID_FIELD');$fields=match($e['type']){'SESSION_START'=>['config'],'RULES_UPDATE'=>['rules'],'TRANSFER'=>['customer','account_id','amount','rail','device_id','geo','counterparty'],'MFS_CASHOUT'=>['customer','account_id','amount','agent_id','geo'],'CARD_TXN'=>['customer','account_id','amount','card_id','merchant','entry_mode'],'BILL_PAY'=>['customer','account_id','amount','biller_category'],'SALARY_CREDIT'=>['customer','account_id','amount','source'],'REMITTANCE_IN'=>['customer','account_id','amount','source_country'],'LOGIN'=>['customer','device_id','geo','success'],'SIM_SWAP'=>['customer'],'DEVICE_CHANGE'=>['customer','old_device_id','new_device_id'],'PASSWORD_RESET'=>['customer','device_id','method'],'BENEFICIARY_ADD'=>['customer','beneficiary'],'ANALYST_VERDICT'=>['ref_seq','verdict'],default=>[]};foreach($fields as $k)if(!isset($e[$k]))throw new EngineException('MISSING_FIELD');if(isset($e['amount'])&&(!is_int($e['amount'])||$e['amount']<=0))throw new EngineException('INVALID_FIELD');if(isset($e['rail'])&&!in_array($e['rail'],['NPSB','BEFTN','RTGS','INTERNAL'],true))throw new EngineException('INVALID_FIELD');if(isset($e['verdict'])&&!in_array($e['verdict'],['FRAUD','LEGIT'],true))throw new EngineException('INVALID_FIELD');}
    private function ack():array{return ['decision'=>'ACK','reason_codes'=>['NONE'],'matched_rules'=>[],'actions'=>[]];}
    private function canonical(array $v):string{$sort=function(&$a)use(&$sort){if(!is_array($a))return;ksort($a);foreach($a as &$x)$sort($x);};$sort($v);return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
}
