<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
class NightWatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_night_zero_fixture_processes_expected_decisions(): void
    {
        $fixture=json_decode(file_get_contents(__DIR__.'/../Fixtures/Night_Watch_Night_0.json'),true);
        foreach($fixture['deliveries'] as $delivery){
            $response=$this->postJson('/api/decide',$delivery['event']);
            $response->assertStatus($delivery['status']);
            $response->assertJson($delivery['body']);
        }
    }

    public function test_duplicate_event_is_replayed_exactly(): void
    {
        $fixture=json_decode(file_get_contents(__DIR__.'/../Fixtures/Night_Watch_Night_0.json'),true);
        $start=$fixture['deliveries'][0]['event'];
        $first=$this->postJson('/decide',$start)->assertOk();
        $second=$this->postJson('/decide',$start);
        $second->assertOk()->assertExactJson($first->json());
    }

    public function test_invalid_payload_same_sequence_returns_payload_mismatch(): void
    {
        $fixture=json_decode(file_get_contents(__DIR__.'/../Fixtures/Night_Watch_Night_0.json'),true);
        $start=$fixture['deliveries'][0]['event'];
        $this->postJson('/api/decide',$start)->assertOk();
        $changed=$start;
        $changed['config']['night_end']='2030-01-01T00:00:00+06:00';
        $this->postJson('/api/decide',$changed)->assertStatus(409)->assertJson(['error'=>'PAYLOAD_MISMATCH']);
    }

    public function test_malformed_json_returns_malformed_json(): void
    {
        $this->call('POST','/api/decide',[],[],[],['CONTENT_TYPE'=>'application/json'],'{bad')
            ->assertStatus(400)
            ->assertJson(['error'=>'MALFORMED_JSON']);
    }

    public function test_session_isolation_keeps_balances_separate(): void
    {
        $fixture=json_decode(file_get_contents(__DIR__.'/../Fixtures/Night_Watch_Night_0.json'),true);
        $a=$fixture['deliveries'][0]['event'];
        $b=$a;
        $a['session_id']='ISOLATION-A';
        $b['session_id']='ISOLATION-B';
        $this->postJson('/api/decide',$a)->assertOk();
        $this->postJson('/api/decide',$b)->assertOk();
        $this->assertDatabaseCount('nw_sessions',2);
    }

    public function test_incoming_credit_is_approved_on_frozen_account(): void
    {
        $start=[
            'session_id'=>'FREEZE-CREDIT',
            'seq'=>1,'received_at'=>'2026-12-10T22:30:00+06:00','ts'=>'2026-12-10T22:30:00+06:00','type'=>'SESSION_START',
            'config'=>[
                'night_start'=>'2026-12-10T22:30:00+06:00','night_end'=>'2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour'=>5,'gap_timeout_ms'=>1500,
                'accounts'=>[['account_id'=>'A-1','customer_id'=>'C-1','balance'=>1000]],
                'rules'=>['version'=>'R-1','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[]],
            ],
        ];
        $this->postJson('/api/decide',$start)->assertOk();
        $freeze=[
            'session_id'=>'FREEZE-CREDIT','seq'=>3,'received_at'=>'2026-12-10T22:31:00+06:00','ts'=>'2026-12-10T22:31:00+06:00','type'=>'CARD_TXN',
            'customer'=>['id'=>'C-1'],'account_id'=>'A-1','amount'=>100,'card_id'=>'CARD-1','merchant'=>'Test','entry_mode'=>'PIN',
        ];
        $rules=[
            'session_id'=>'FREEZE-CREDIT','seq'=>2,'received_at'=>'2026-12-10T22:32:00+06:00','ts'=>'2026-12-10T22:32:00+06:00','type'=>'RULES_UPDATE',
            'rules'=>['version'=>'R-2','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'R-FREEZE','priority'=>1,'enabled'=>true,'text'=>'Decline it as card testing and freeze the account when the amount is at least 1 Taka, and don\'t check any further rules.'],
            ]],
        ];
        $this->postJson('/api/decide',$rules)->assertOk();
        $this->postJson('/api/decide',$freeze)->assertJsonFragment(['decision'=>'DECLINE']);
        $credit=[
            'session_id'=>'FREEZE-CREDIT','seq'=>4,'received_at'=>'2026-12-10T22:33:00+06:00','ts'=>'2026-12-10T22:33:00+06:00','type'=>'SALARY_CREDIT',
            'customer'=>['id'=>'C-1'],'account_id'=>'A-1','amount'=>500,'source'=>'Employer',
        ];
        $this->postJson('/api/decide',$credit)->assertJsonFragment(['decision'=>'APPROVE','balance_after'=>1500]);
    }

    public function test_analyst_operations_require_authorized_token_when_enabled(): void
    {
        putenv('NIGHT_WATCH_AUTH_REQUIRED=true');
        putenv('NIGHT_WATCH_ANALYST_TOKEN=test-analyst-token');
        $_ENV['NIGHT_WATCH_AUTH_REQUIRED']='true';
        $_ENV['NIGHT_WATCH_ANALYST_TOKEN']='test-analyst-token';
        $event=['session_id'=>'NO-AUTH','seq'=>1,'received_at'=>'2026-12-10T22:30:00+06:00','ts'=>'2026-12-10T22:30:00+06:00','type'=>'SESSION_START','config'=>['night_start'=>'2026-12-10T22:30:00+06:00','night_end'=>'2026-12-11T04:00:00+06:00','hold_capacity_per_hour'=>5,'gap_timeout_ms'=>20,'accounts'=>[['account_id'=>'A-1','customer_id'=>'C-1','balance'=>1000]],'rules'=>['version'=>'R-1','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[]]]];
        $this->postJson('/api/decide',$event)->assertOk();
        $rules=['session_id'=>'NO-AUTH','seq'=>2,'received_at'=>'2026-12-10T22:31:00+06:00','ts'=>'2026-12-10T22:31:00+06:00','type'=>'RULES_UPDATE','rules'=>['version'=>'R-2','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[]]];
        $this->postJson('/api/decide',$rules)->assertStatus(401)->assertJson(['error'=>'UNAUTHORIZED']);
        $this->withHeader('Authorization','Bearer test-analyst-token')->postJson('/api/decide',$rules)->assertOk();
        putenv('NIGHT_WATCH_AUTH_REQUIRED=false');
        unset($_ENV['NIGHT_WATCH_AUTH_REQUIRED'],$_ENV['NIGHT_WATCH_ANALYST_TOKEN']);
    }

    public function test_out_of_order_event_is_recovered_by_gap_timeout(): void
    {
        $start=['session_id'=>'GAP-QA','seq'=>1,'received_at'=>'2026-12-10T22:30:00+06:00','ts'=>'2026-12-10T22:30:00+06:00','type'=>'SESSION_START','config'=>['night_start'=>'2026-12-10T22:30:00+06:00','night_end'=>'2026-12-11T04:00:00+06:00','hold_capacity_per_hour'=>5,'gap_timeout_ms'=>50,'accounts'=>[['account_id'=>'A-1','customer_id'=>'C-1','balance'=>1000]],'rules'=>['version'=>'R-1','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[]]]];
        $this->postJson('/api/decide',$start)->assertOk();
        $late=['session_id'=>'GAP-QA','seq'=>3,'received_at'=>'2026-12-10T22:32:00+06:00','ts'=>'2026-12-10T22:32:00+06:00','type'=>'LOGIN','customer'=>['id'=>'C-1'],'device_id'=>'D-1','geo'=>'Dhaka','success'=>true];
        $this->postJson('/api/decide',$late)->assertOk();
        $this->assertDatabaseHas('nw_dropped_sequences',['session_id'=>'GAP-QA','seq'=>2]);
        $this->postJson('/api/decide',$late)->assertOk();
    }

    public function test_complete_hold_fraud_workflow_releases_reservation(): void
    {
        $start=[
            'session_id'=>'HOLD-FRAUD','seq'=>1,
            'received_at'=>'2026-12-10T22:30:00+06:00','ts'=>'2026-12-10T22:30:00+06:00','type'=>'SESSION_START',
            'config'=>[
                'night_start'=>'2026-12-10T22:30:00+06:00','night_end'=>'2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour'=>5,'gap_timeout_ms'=>50,
                'accounts'=>[['account_id'=>'A-HOLD','customer_id'=>'C-HOLD','balance'=>1000]],
                'rules'=>[
                    'version'=>'R-HOLD','default'=>['decision'=>'APPROVE','reason'=>'NONE'],
                    'rules'=>[['id'=>'R-HOLD','priority'=>1,'enabled'=>true,'text'=>'Hold it for the analysts as an account takeover if the amount is at least 100 Taka, and keep checking the rest.']]
                ]
            ]
        ];
        $this->postJson('/api/decide',$start)->assertOk();
        $transfer=['session_id'=>'HOLD-FRAUD','seq'=>2,'received_at'=>'2026-12-10T22:31:00+06:00','ts'=>'2026-12-10T22:31:00+06:00','type'=>'TRANSFER','customer'=>['id'=>'C-HOLD'],'account_id'=>'A-HOLD','rail'=>'INTERNAL','device_id'=>'D-HOLD','geo'=>'Dhaka','counterparty'=>['account_id'=>'A-PAYEE','bank'=>'Byte City','name'=>'Payee','first_seen'=>null],'amount'=>200];
        $this->postJson('/api/decide',$transfer)->assertJsonFragment(['decision'=>'HOLD','balance_after'=>800]);
        $fraud=['session_id'=>'HOLD-FRAUD','seq'=>3,'received_at'=>'2026-12-10T22:32:00+06:00','ts'=>'2026-12-10T22:32:00+06:00','type'=>'ANALYST_VERDICT','ref_seq'=>2,'verdict'=>'FRAUD'];
        $this->postJson('/api/decide',$fraud)->assertOk();
        $this->assertDatabaseHas('nw_holds',['session_id'=>'HOLD-FRAUD','event_seq'=>2,'status'=>'RESOLVED','verdict'=>'FRAUD']);
        $this->assertDatabaseHas('nw_verdicts',['session_id'=>'HOLD-FRAUD','ref_seq'=>2,'verdict'=>'FRAUD']);
    }

    public function test_complete_hold_legit_workflow_captures_and_credits(): void
    {
        $start=[
            'session_id'=>'HOLD-LEGIT','seq'=>1,
            'received_at'=>'2026-12-10T22:30:00+06:00','ts'=>'2026-12-10T22:30:00+06:00','type'=>'SESSION_START',
            'config'=>[
                'night_start'=>'2026-12-10T22:30:00+06:00','night_end'=>'2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour'=>5,'gap_timeout_ms'=>50,
                'accounts'=>[['account_id'=>'A-HOLD','customer_id'=>'C-HOLD','balance'=>1000],['account_id'=>'A-PAYEE','customer_id'=>'C-PAYEE','balance'=>100]],
                'rules'=>[
                    'version'=>'R-HOLD','default'=>['decision'=>'APPROVE','reason'=>'NONE'],
                    'rules'=>[['id'=>'R-HOLD','priority'=>1,'enabled'=>true,'text'=>'Hold it for the analysts as an account takeover if the amount is at least 100 Taka, and keep checking the rest.']]
                ]
            ]
        ];
        $this->postJson('/api/decide',$start)->assertOk();
        $transfer=['session_id'=>'HOLD-LEGIT','seq'=>2,'received_at'=>'2026-12-10T22:31:00+06:00','ts'=>'2026-12-10T22:31:00+06:00','type'=>'TRANSFER','customer'=>['id'=>'C-HOLD'],'account_id'=>'A-HOLD','rail'=>'INTERNAL','device_id'=>'D-HOLD','geo'=>'Dhaka','counterparty'=>['account_id'=>'A-PAYEE','bank'=>'Byte City','name'=>'Payee','first_seen'=>null],'amount'=>200];
        $this->postJson('/api/decide',$transfer)->assertJsonFragment(['decision'=>'HOLD','balance_after'=>800]);
        $legit=['session_id'=>'HOLD-LEGIT','seq'=>3,'received_at'=>'2026-12-12T22:32:00+06:00','ts'=>'2026-12-10T22:32:00+06:00','type'=>'ANALYST_VERDICT','ref_seq'=>2,'verdict'=>'LEGIT'];
        $this->postJson('/api/decide',$legit)->assertOk();
        $this->assertDatabaseHas('nw_holds',['session_id'=>'HOLD-LEGIT','event_seq'=>2,'status'=>'RESOLVED','verdict'=>'LEGIT']);
        $this->assertDatabaseHas('nw_ledger_entries',['session_id'=>'HOLD-LEGIT','account_id'=>'A-PAYEE','entry_type'=>'CREDIT','amount'=>200]);
    }

}
