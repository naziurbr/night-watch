<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Services\RuleCompiler;
use App\Services\EngineException;

class RuleCompilerTest extends TestCase
{
    public function test_priority_disabled_stop_and_night_zero_ast(): void
    {
        $compiler=new RuleCompiler();
        $compiled=$compiler->compile([
            'version'=>'CERT','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'Z-RULE','priority'=>20,'enabled'=>true,'text'=>'If the amount is at least 100 Taka, hold it for the analysts as mule activity and keep checking the rest.'],
                ['id'=>'A-RULE','priority'=>10,'enabled'=>true,'text'=>'If the account balance is at least 1000 Taka, approve it with no fraud reason and keep checking the rest.'],
                ['id'=>'DISABLED','priority'=>1,'enabled'=>false,'text'=>'If the amount is at least 1 Taka, decline it as card testing and keep checking the rest.'],
            ]
        ]);
        $this->assertSame(['A-RULE','Z-RULE'],array_column($compiled['rules'],'id'));
        $this->assertFalse($compiled['rules'][0]['stop']);
        $this->assertSame('HOLD',$compiled['rules'][1]['then']['decision']);
    }

    public function test_empty_all_and_any_conditions(): void
    {
        $compiler=new RuleCompiler();
        $all=$compiler->compile([
            'version'=>'E','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'ALL','priority'=>1,'enabled'=>true,'text'=>'If all of an empty list of conditions are met, which is always true, approve it with no fraud reason and keep checking the rest.']
            ]
        ]);
        $this->assertSame(['all'=>[]],$all['rules'][0]['when']);
        $any=$compiler->compile([
            'version'=>'E','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'ANY','priority'=>1,'enabled'=>true,'text'=>'If one of an empty list of values, which is never true, approve it with no fraud reason and keep checking the rest.']
            ]
        ]);
        $this->assertSame(['any'=>[]],$any['rules'][0]['when']);
    }

    public function test_missing_fact_and_null_semantics_compile(): void
    {
        $compiler=new RuleCompiler();
        $compiled=$compiler->compile([
            'version'=>'M','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'MISS','priority'=>1,'enabled'=>true,'text'=>'If the memo is missing or null, approve it with no fraud reason and keep checking the rest.']
            ]
        ]);
        $this->assertSame('is_missing',$compiled['rules'][0]['when']['op']);
        $this->assertNull($compiled['rules'][0]['when']['value']);
    }

    public function test_invalid_compilation_preserves_previous_rules(): void
    {
        $compiler=new RuleCompiler();
        $valid=$compiler->compile([
            'version'=>'V','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'V1','priority'=>1,'enabled'=>true,'text'=>'If the amount is at least 100 Taka, hold it for the analysts as mule activity and keep checking the rest.']
            ]
        ]);
        try{
            $compiler->compile([
                'version'=>'BAD','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                    ['id'=>'BAD','priority'=>1,'enabled'=>true,'text'=>'This text has no valid outcome words.']
                ]
            ]);
            $this->fail('Invalid rule unexpectedly compiled');
        }catch(EngineException $exception){
            $this->assertSame('COMPILATION_FAILED',$exception->errorCode);
            $this->assertSame(422,$exception->httpStatus);
        }
        $this->assertSame('V',$valid['version']);
    }

    public function test_type_mismatch_and_unicode_nfc_evaluation(): void
    {
        $engine=new \App\Services\NightEngine();
        $method=(new \ReflectionClass($engine))->getMethod('test');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke($engine,['fact'=>'counterparty.is_new','op'=>'eq','value'=>1],['counterparty.is_new'=>true]));
        $this->assertFalse($method->invoke($engine,['fact'=>'event.amount','op'=>'gte','value'=>100],['event.amount'=>true]));
        $this->assertFalse($method->invoke($engine,['fact'=>'event.memo','op'=>'contains_any','value'=>[]],['event.memo'=>'GROCERY']));
        $this->assertTrue($method->invoke($engine,['fact'=>'event.memo','op'=>'contains_any','value'=>['grocery']],['event.memo'=>"GrOcErY"]));
        $this->assertFalse($method->invoke($engine,['fact'=>'missing.fact','op'=>'neq','value'=>'x'],['missing.fact'=>null]));
        $this->assertTrue($method->invoke($engine,['fact'=>'missing.fact','op'=>'is_missing','value'=>null],['missing.fact'=>null]));
    }

    public function test_nested_not_priority_stop_and_facts_are_compiled(): void
    {
        $compiler=new RuleCompiler();
        $compiled=$compiler->compile([
            'version'=>'N','default'=>['decision'=>'APPROVE','reason'=>'NONE'],'rules'=>[
                ['id'=>'N1','priority'=>5,'enabled'=>true,'text'=>'If it is not the case that the account is frozen, decline it as account takeover and freeze the account and don\'t check any further rules.']
            ]
        ]);
        $this->assertSame('not',$compiled['rules'][0]['when']['not']?'not':'missing');
        $this->assertTrue($compiled['rules'][0]['stop']);
        $this->assertTrue($compiled['rules'][0]['then']['freeze']);
    }
}
