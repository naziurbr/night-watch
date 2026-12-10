<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Services\NightEngine;
use Throwable;
class DecisionController
{
    public function decide(Request $request, NightEngine $engine): JsonResponse
    {
        $event = $request->json()->all();
        $raw = $request->getContent();
        if (!$request->isJson() || $raw === '' || json_decode($raw, true) === null) {
            return response()->json(['error'=>'MALFORMED_JSON'],400);
        }
        if (!is_array($event) || $event === []) return response()->json(['error'=>'MALFORMED_JSON'],400);
        if (in_array($event['type']??null,['ANALYST_VERDICT','RULES_UPDATE'],true)
            && filter_var(env('NIGHT_WATCH_AUTH_REQUIRED','false'),FILTER_VALIDATE_BOOL)) {
            $configured=trim((string)env('NIGHT_WATCH_ANALYST_TOKEN',''));
            $present=trim((string)$request->header('Authorization',''));
            $token=str_starts_with(strtolower($present),'bearer ') ? trim(substr($present,7)) : '';
            if($configured=== '' || !hash_equals($configured,$token)) {
                return response()->json(['error'=>'UNAUTHORIZED'],401);
            }
        }
        try { $result = $engine->handle($event); return response()->json($result['body'], $result['status'] ?? 200); }
        catch (\App\Services\EngineException $e) { return response()->json(['error'=>$e->errorCode],$e->httpStatus); }
        catch (Throwable $e) { report($e); return response()->json(['error'=>'INVALID_FIELD'],400); }
    }
}
