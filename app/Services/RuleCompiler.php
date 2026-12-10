<?php
namespace App\Services;

/**
 * Deterministic compiler for the official English rule language.
 * Unknown keyword names intentionally compile as missing facts; they must not invent values.
 */
class RuleCompiler
{
    private const REASONS=['ACCOUNT_TAKEOVER','MULE_ACTIVITY','SOCIAL_ENGINEERING_SCAM','CARD_TESTING','DORMANT_REACTIVATION','NONE'];
    private const DECISIONS=['APPROVE','HOLD','DECLINE'];

    public function compile(array $ruleset): array
    {
        if(!is_array($ruleset['default']??null)||!isset($ruleset['default']['decision'],$ruleset['default']['reason'])||!is_array($ruleset['rules']??null)){
            throw new EngineException('COMPILATION_FAILED',422);
        }
        if(!in_array($ruleset['default']['decision'],self::DECISIONS,true)||!in_array($ruleset['default']['reason'],self::REASONS,true)){
            throw new EngineException('COMPILATION_FAILED',422);
        }
        $compiled=[];
        foreach($ruleset['rules'] as $rule){
            if(!is_array($rule)||!array_key_exists('id',$rule)||!is_string($rule['id']??null)||!array_key_exists('priority',$rule)||!is_int($rule['priority'])||!array_key_exists('enabled',$rule)||!is_bool($rule['enabled'])||!is_string($rule['text']??null)){
                throw new EngineException('COMPILATION_FAILED',422);
            }
            if(!$rule['enabled']) continue;
            $compiled[]=['id'=>$rule['id'],'priority'=>$rule['priority'],'enabled'=>true]+$this->parseText($rule['text']);
        }
        usort($compiled,function(array $a,array $b):int{
            $priority=$a['priority']<=>$b['priority'];
            return $priority!==0?$priority:strcmp($a['id'],$b['id']);
        });
        return ['version'=>$ruleset['version']??'','default'=>$ruleset['default'],'rules'=>$compiled];
    }

    private function parseText(string $text): array
    {
        $decision=null;
        if(preg_match('/\bapprove it\b/iu',$text)) $decision='APPROVE';
        if(preg_match('/\bhold it\b/iu',$text)) $decision='HOLD';
        if(preg_match('/\bdecline it\b/iu',$text)) $decision='DECLINE';

        $reason='NONE';
        foreach([
            'ACCOUNT_TAKEOVER'=>'account takeover',
            'MULE_ACTIVITY'=>'mule activity',
            'SOCIAL_ENGINEERING_SCAM'=>'social engineering scam',
            'CARD_TESTING'=>'card testing',
            'DORMANT_REACTIVATION'=>'dormant reactivation',
        ] as $code=>$phrase){
            if(preg_match('/\b(?:as (?:an )?|with no fraud reason )'.$phrase.'\b/iu',$text)) $reason=$code;
        }

        $stopMatch=null;
        if(preg_match('/(?:don\'t check any further rules|keep checking the rest)/iu',$text,$stopMatch)!==1){
            throw new EngineException('COMPILATION_FAILED',422);
        }
        $stop=(bool)preg_match('/don\'t check any further rules/iu',$stopMatch[0]);
        $freeze=$decision==='DECLINE'&&preg_match('/\band freeze the account\b/iu',$text);
        $condition=$this->condition($text);
        if($decision===null||$condition===null){
            throw new EngineException('COMPILATION_FAILED',422);
        }
        return ['when'=>$condition,'then'=>['decision'=>$decision,'reason'=>$reason,'freeze'=>$freeze],'stop'=>$stop];
    }

    private function condition(string $text): ?array
    {
        if(preg_match('/all of an empty list of conditions are met, which is always true/iu',$text)) return ['all'=>[]];
        if(preg_match('/one of an empty list of values, which is never true/iu',$text)) return ['any'=>[]];
        $leaves=$this->scanLeaves($text);
        if($leaves===[]) return null;

        $amountIndex=null;$outIndex=null;
        $alternativesBuilt=false;
        foreach($leaves as $i=>$leaf){
            if(($leaf['fact']??null)==='event.amount') $amountIndex=$i;
            if(str_starts_with($leaf['fact']??'', 'f.out_count_')) $outIndex=$i;
        }
        if($amountIndex!==null&&$outIndex!==null&&preg_match('/either|or the account|or this account/iu',$text)){
            $base=[];
            foreach($leaves as $i=>$leaf) if($i!==$amountIndex&&$i!==$outIndex)$base[]=$leaf;
            $base[]=['any'=>[$leaves[$amountIndex],$leaves[$outIndex]]];
            $leaves=$base;
            $alternativesBuilt=true;
        }

        if(preg_match('/it is not the case that/iu',$text)){
            $covered=count($leaves)>1?['all'=>$leaves]:$leaves[0];
            return ['not'=>$covered];
        }
        if($alternativesBuilt){
            return count($leaves)>1?['all'=>$leaves]:$leaves[0];
        }
        if(preg_match('/either\b|any one of these\b|one of these\b/iu',$text)&&count($leaves)>1){
            return ['any'=>$leaves];
        }
        if(preg_match('/both\b|all of these\b|three things\b/iu',$text)&&count($leaves)>1){
            return ['all'=>$leaves];
        }
        return count($leaves)>1?['all'=>$leaves]:$leaves[0];
    }

    private function scanLeaves(string $text): array
    {
        $leaves=[];
        $add=function(array $leaf) use (&$leaves):void{
            foreach($leaves as $existing) if($existing===$leaf)return;
            $leaves[]=$leaf;
        };

        // Minutes-since and windowed failure features.
        if(preg_match('/(?:SIM was swapped|latest SIM swap|SIM swap).{0,50}?(-?\d+) minutes? ago or less/iu',$text,$m)) $add($this->leaf('f.mins_since_sim_swap','lte',(int)$m[1]));
        if(preg_match('/(?:latest |last )?(?:successful )?login.{0,40}?(-?\d+) minutes? ago or less/iu',$text,$m)) $add($this->leaf('f.mins_since_login','lte',(int)$m[1]));
        if(preg_match('/latest device change.{0,40}?(-?\d+) minutes? ago or less/iu',$text,$m)) $add($this->leaf('f.mins_since_device_change','lte',(int)$m[1]));
        if(preg_match('/latest (?:failed login|login failure).{0,40}?(-?\d+) minutes? ago or less/iu',$text,$m)) $add($this->leaf('f.mins_since_fail','lte',(int)$m[1]));
        if(preg_match('/latest outgoing payment.{0,40}?(-?\d+) minutes? ago or less/iu',$text,$m)) $add($this->leaf('f.mins_since_out','lte',(int)$m[1]));
        if(preg_match('/latest password reset.{0,40}?(-?\d+) minutes? ago or less/iu',$text,$m)) $add($this->leaf('f.mins_since_reset','lte',(int)$m[1]));

        // Numeric feature forms.
        if(preg_match('/failed to log in (-?\d+) or more times in the (-?\d+) minutes? before/iu',$text,$m)){
            $add($this->leaf('f.failed_logins_'.$m[2].'m','gte',(int)$m[1]));
        }elseif(preg_match('/failed logins?.{0,30}?(-?\d+) or more.{0,30}?(-?\d+) minutes?/iu',$text,$m)){
            $add($this->leaf('f.failed_logins_'.$m[2].'m','gte',(int)$m[1]));
        }
        if(preg_match('/(-?\d+) or more outgoing payments?.{0,100}?in the (-?\d+) minutes? before/iu',$text,$m)){
            $add($this->leaf('f.out_count_'.$m[2].'m','gte',(int)$m[1]));
        }elseif(preg_match('/at least (-?\d+) outgoing payments?.{0,100}?in the (-?\d+) minutes?/iu',$text,$m)){
            $add($this->leaf('f.out_count_'.$m[2].'m','gte',(int)$m[1]));
        }

        // Amount and built-ins.
        $amountFound=false;
        if(preg_match('/amount.{0,20}more than\s*(-?\d+)/iu',$text,$m)){
            $add($this->leaf('event.amount','gt',(int)$m[1]));
            $amountFound=true;
        }elseif(preg_match('/amount.{0,20}less than\s*(-?\d+)/iu',$text,$m)){
            $add($this->leaf('event.amount','lt',(int)$m[1]));
            $amountFound=true;
        }elseif(preg_match('/amount.{0,30}(?:is at least|at least)\s*(-?\d+)/iu',$text,$m)){
            $add($this->leaf('event.amount','gte',(int)$m[1]));
            $amountFound=true;
        }elseif(preg_match('/amount.{0,30}(-?\d+)\s*Taka?\s*or more/iu',$text,$m)){
            $add($this->leaf('event.amount','gte',(int)$m[1]));
            $amountFound=true;
        }elseif(preg_match('/amount.{0,30}(?:is )?(-?\d+)\s*Taka?\s*or less|amount.{0,30}no more than\s*(-?\d+)/iu',$text,$m)){
            $number=(int)($m[1]!==''?$m[1]:($m[2]??0));
            $add($this->leaf('event.amount','lte',$number));
            $amountFound=true;
        }
        if(preg_match('/account balance.{0,30}(?:is at least|at least)\s*(-?\d+)/iu',$text,$m)){
            $add($this->leaf('account.balance','gte',(int)$m[1]));
        }
        if(preg_match('/(?:payee.{0,60}never paid|transfer to a payee (?:this customer )?has never paid|never paid (?:this )?payee|customer has never paid)/iu',$text)) $add($this->leaf('counterparty.is_new','eq',true));
        if(preg_match('/(?:payee|counterparty).{0,50}confirmed fraud/iu',$text)) $add($this->leaf('counterparty.confirmed_fraud','eq',true));
        if(preg_match('/(?:geo is|geo equals).{0,30}(?:customer.s home|home city|home district)/iu',$text)) $add($this->leaf('txn.geo_is_home','eq',true));
        if(preg_match('/account is frozen/iu',$text)) $add($this->leaf('account.is_frozen','eq',true));

        // Missing facts.
        if(preg_match('/([a-z][a-z0-9_.]*|[a-z][a-z ]{3,40}) is missing or null/iu',$text,$m)){
            $known=$this->factNameForMeaning(trim($m[1]));
            if($known!==null) $add($this->leaf($known,'is_missing',null));
        }

        // Strict event booleans and enum/scalar comparisons.
        $scalarMappings=[
            'event.type'=>'event type',
            'event.rail'=>'rail',
            'event.customer.segment'=>'customer segment',
            'event.customer.age_band'=>'age band',
            'event.geo'=>'geo',
            'event.device_id'=>'device',
            'event.card_id'=>'card',
            'event.merchant.category'=>'merchant category',
            'event.merchant.country'=>'merchant country',
            'event.entry_mode'=>'entry mode',
            'event.biller_category'=>'biller category',
            'event.source'=>'salary source',
            'event.source_country'=>'remittance source country',
            'event.success'=>'login success',
            'event.method'=>'reset method',
            'event.ref_seq'=>'verdict reference sequence',
            'event.verdict'=>'verdict',
        ];
        foreach($scalarMappings as $fact=>$meaning){
            if(!preg_match('/'.$this->regexQuote($meaning).'(.{0,100})/iu',$text,$context)) continue;
            $tail=$context[1];
            if(preg_match('/is missing or null/iu',$tail)){$add($this->leaf($fact,'is_missing',null));continue;}
            if(preg_match('/is not equal to\s+(.+?)(?:,|\.| and | or |$)/iu',$tail,$m)){$add($this->leaf($fact,'neq',$this->parseOpenValue($m[1])));continue;}
            if(preg_match('/is equal to\s+(.+?)(?:,|\.| and | or |$)/iu',$tail,$m)){$add($this->leaf($fact,'eq',$this->parseOpenValue($m[1])));continue;}
            if(preg_match('/equals?\s+(.+?)(?:,|\.| and | or |$)/iu',$tail,$m)){$add($this->leaf($fact,'eq',$this->parseOpenValue($m[1])));continue;}
            if(preg_match('/is (true|false|null)\b/iu',$tail,$m)){$add($this->leaf($fact,'eq',$m[1]==='true'?true:($m[1]==='false'?false:null)));continue;}
        }

        // is one of / is none of list.
        if(preg_match('/(.+?) is one of these:\s*(.+?)(?:\.|, (?:and |or )| then)/iu',$text,$m)){
            $fact=$this->factNameForMeaning(trim($m[1]));
            if($fact) $add($this->leaf($fact,'in',$this->parseQuotedList($m[2])));
        }
        if(preg_match('/(.+?) is none of these:\s*(.+?)(?:\.|, (?:and |or )| then)/iu',$text,$m)){
            $fact=$this->factNameForMeaning(trim($m[1]));
            if($fact) $add($this->leaf($fact,'not_in',$this->parseQuotedList($m[2])));
        }
        if(preg_match('/contains any of these, ignoring case:\s*(.+?)(?:\.|, (?:and |or )| then)/iu',$text,$m)){
            $add($this->leaf('event.memo','contains_any',$this->parseQuotedList($m[1])));
        }

        // Generic unknown facts remain missing, but do not silently accept text with no recognized condition.
        if(preg_match('/\bis missing or null\b/iu',$text)&&$leaves===[]) return null;
        return $leaves;
    }

    private function factNameForMeaning(string $meaning): ?string
    {
        $meaning=mb_strtolower(trim($meaning));
        $map=[
            'payee is new'=>'counterparty.is_new',
            'payee confirmed fraud'=>'counterparty.confirmed_fraud',
            'account balance'=>'account.balance',
            'home geo'=>'txn.geo_is_home',
            'hour'=>'txn.hour',
            'amount percentage of monthly average'=>'txn.amount_pct_of_monthly_avg',
            'memo'=>'event.memo',
            'merchant category'=>'event.merchant.category',
            'merchant country'=>'event.merchant.country',
        ];
        foreach($map as $phrase=>$fact) if(str_contains($meaning,$phrase)) return $fact;
        return null;
    }

    private function parseQuotedList(string $text): array
    {
        preg_match_all('/"([^"]*)"/u',$text,$matches);
        return $matches[1]??[];
    }

    private function parseOpenValue(string $text): mixed
    {
        $text=trim(trim($text),",. ");
        if(preg_match('/^the number (-?\d+)$/iu',$text,$m)) return (int)$m[1];
        if(preg_match('/^the string "([^"]*)"$/iu',$text,$m)) return $m[1];
        if(strtolower($text)==='true') return true;
        if(strtolower($text)==='false') return false;
        if(strtolower($text)==='null') return null;
        if(preg_match('/^-?\d+$/',$text)) return (int)$text;
        if(preg_match('/^"([^"]*)"$/u',$text,$m)) return $m[1];
        return $text;
    }

    private function regexQuote(string $text): string
    {
        return preg_quote($text,'/');
    }

    private function leaf(string $fact,string $op,mixed $value): array
    {
        return ['fact'=>$fact,'op'=>$op,'value'=>$value];
    }
}
