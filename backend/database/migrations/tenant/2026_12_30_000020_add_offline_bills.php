<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bills that a till made without internet, exactly as they arrived. The customer has already left with
        // the goods, so a bill that cannot be recorded waits here for a manager instead of being refused.
        Schema::create('offline_bills', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->foreignId('shift_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete(); // the cashier
            $t->foreignId('sent_by')->constrained('users')->restrictOnDelete();
            $t->uuid('client_uuid');
            $t->string('number', 60); // printed on the customer's receipt
            $t->timestamp('sold_at');
            $t->decimal('total', 18, 3);
            $t->jsonb('payload');
            $t->string('status', 20)->default('waiting'); // waiting, done, discarded
            $t->string('problem', 500)->nullable(); // why it is not recorded yet
            $t->string('remark', 500)->nullable(); // recorded, but somebody should look at it
            $t->foreignId('sale_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('reason')->nullable(); // why it was discarded
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->unique(['company_id', 'client_uuid']);
            $t->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_bills');
    }
};
