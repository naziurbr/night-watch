<?php
namespace App\Http\Controllers;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
class DashboardController
{
    public function summary(): JsonResponse
    {
        $events=DB::table('nw_events')->orderByDesc('created_at')->get();
        $decisions=[];
        foreach($events as $event){
            $body=json_decode($event->response,true);
            $decisions[]=['session_id'=>$event->session_id,'seq'=>$event->seq,'type'=>$event->type,'decision'=>$body['decision']??'ACK','reason_codes'=>$body['reason_codes']??[],'matched_rules'=>$body['matched_rules']??[],'balance_after'=>$body['balance_after']??null,'event_ts'=>$event->event_ts,'payload'=>json_decode($event->payload,true)];
        }
        $counts=['APPROVE'=>0,'HOLD'=>0,'DECLINE'=>0,'ACK'=>0];
        foreach($decisions as $decision) $counts[$decision['decision']] = ($counts[$decision['decision']] ?? 0)+1;
        $holds=DB::table('nw_holds')->orderByDesc('created_at')->get()->map(function($hold){
            $session=DB::table('nw_sessions')->where('session_id',$hold->session_id)->first();
            return ['id'=>$hold->id,'session_id'=>$hold->session_id,'event_seq'=>$hold->event_seq,'account_id'=>$hold->account_id,'counterparty_account_id'=>$hold->counterparty_account_id,'event_type'=>$hold->event_type,'amount'=>(float)$hold->amount,'status'=>$hold->status,'verdict'=>$hold->verdict,'last_seq'=>$session?(int)$session->last_seq:0,'created_at'=>$hold->created_at];
        });
        $sessions=DB::table('nw_sessions')->orderByDesc('updated_at')->get(['session_id','last_seq','updated_at']);
        $accounts=[];
        foreach(DB::table('nw_sessions')->get(['session_id','state']) as $session){
            $state=json_decode($session->state,true);
            foreach($state['accounts']??[] as $accountId=>$account) $accounts[]=['session_id'=>$session->session_id,'account_id'=>$accountId,'balance'=>(float)$account['balance'],'frozen'=>(bool)$account['frozen'],'held'=>array_sum(array_map(fn($hold)=>($hold['account_id']===$accountId && ($hold['status']??'')==='OPEN')?(float)$hold['amount']:0,$state['holds']??[]))];
        }
        return response()->json(['health'=>'ok','counts'=>$counts,'decisions'=>array_slice($decisions,0,100),'holds'=>$holds,'accounts'=>$accounts,'sessions'=>$sessions]);
    }

    public function sessions(): JsonResponse
    {
        $sessions=DB::table('nw_sessions')->orderByDesc('updated_at')->get()->map(function($session){
            $state=json_decode($session->state,true);
            return ['session_id'=>$session->session_id,'last_seq'=>$session->last_seq,'rules_version'=>$state['rules']['version']??null,'account_count'=>count($state['accounts']??[]),'hold_count'=>count(array_filter($state['holds']??[],fn($hold)=>$hold['status']==='OPEN')),'updated_at'=>$session->updated_at];
        });
        return response()->json(['sessions'=>$sessions]);
    }
}
