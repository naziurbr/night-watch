<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('nw_sessions',function(Blueprint $t){$t->string('session_id')->primary();$t->unsignedBigInteger('last_seq')->default(0);$t->longText('state');$t->timestamps();});
  Schema::create('nw_events',function(Blueprint $t){$t->id();$t->string('session_id');$t->unsignedBigInteger('seq');$t->string('type',40);$t->char('payload_hash',64);$t->longText('payload');$t->longText('response');$t->unsignedSmallInteger('http_status');$t->timestampTz('event_ts');$t->timestamps();$t->unique(['session_id','seq']);$t->foreign('session_id')->references('session_id')->on('nw_sessions')->cascadeOnDelete();$t->index(['session_id','type','event_ts']);});
  Schema::create('nw_ledger_entries',function(Blueprint $t){$t->id();$t->string('session_id');$t->unsignedBigInteger('event_seq');$t->string('account_id');$t->string('entry_type',20);$t->decimal('amount',20,2);$t->string('currency',3)->default('BDT');$t->timestamps();$t->index(['session_id','account_id','event_seq']);$t->foreign('session_id')->references('session_id')->on('nw_sessions')->cascadeOnDelete();});
  Schema::create('nw_holds',function(Blueprint $t){$t->id();$t->string('session_id');$t->unsignedBigInteger('event_seq');$t->string('account_id');$t->string('counterparty_account_id')->nullable();$t->string('event_type',40);$t->decimal('amount',20,2);$t->string('status',20)->default('OPEN');$t->string('verdict',20)->nullable();$t->timestampTz('resolved_at')->nullable();$t->timestamps();$t->unique(['session_id','event_seq']);$t->foreign('session_id')->references('session_id')->on('nw_sessions')->cascadeOnDelete();});
  Schema::create('nw_freezes',function(Blueprint $t){$t->id();$t->string('session_id');$t->string('account_id');$t->unsignedBigInteger('event_seq');$t->string('reason')->nullable();$t->string('status',20)->default('ACTIVE');$t->timestamps();$t->index(['session_id','account_id','status']);});
  Schema::create('nw_verdicts',function(Blueprint $t){$t->id();$t->string('session_id');$t->unsignedBigInteger('ref_seq');$t->string('verdict',20);$t->timestamps();$t->unique(['session_id','ref_seq']);$t->foreign('session_id')->references('session_id')->on('nw_sessions')->cascadeOnDelete();});
  Schema::create('nw_session_event_buffer',function(Blueprint $t){$t->id();$t->string('session_id');$t->unsignedBigInteger('seq');$t->longText('payload');$t->timestamp('received_at')->nullable();$t->timestamps();$t->unique(['session_id','seq']);$t->foreign('session_id')->references('session_id')->on('nw_sessions')->cascadeOnDelete();});
  Schema::create('nw_dropped_sequences',function(Blueprint $t){$t->id();$t->string('session_id');$t->unsignedBigInteger('seq');$t->timestampTz('dropped_at');$t->timestamps();$t->unique(['session_id','seq']);$t->foreign('session_id')->references('session_id')->on('nw_sessions')->cascadeOnDelete();});
 }
 public function down():void{Schema::dropIfExists('nw_dropped_sequences');Schema::dropIfExists('nw_session_event_buffer');Schema::dropIfExists('nw_verdicts');Schema::dropIfExists('nw_freezes');Schema::dropIfExists('nw_holds');Schema::dropIfExists('nw_ledger_entries');Schema::dropIfExists('nw_events');Schema::dropIfExists('nw_sessions');}
};
