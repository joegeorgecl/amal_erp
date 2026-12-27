<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('type'); // asset, liability, equity, income, expense
            $t->unsignedBigInteger('parent_id')->nullable()->index();
            $t->boolean('is_group')->default(false); // groups only add up their children
            $t->string('system_key')->nullable(); // accounts that automatic postings rely on
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['id', 'company_id']);
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'system_key']);
        });
        Schema::table('accounts', fn (Blueprint $t) => $t->foreign(['parent_id', 'company_id'])->references(['id', 'company_id'])->on('accounts')->restrictOnDelete());

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id')->nullable()->index();
            $t->string('number', 30);
            $t->date('entry_date');
            $t->string('description');
            // What caused the entry. The unique index below stops the same event from being posted twice.
            $t->string('source_type', 50);
            $t->string('source_id', 64);
            $t->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->unique(['id', 'company_id']);
            $t->unique(['company_id', 'number']);
            $t->unique(['company_id', 'source_type', 'source_id']);
            $t->index(['company_id', 'entry_date']);
        });
        Schema::table('journal_entries', fn (Blueprint $t) => $t->foreign(['reversal_of_id', 'company_id'])->references(['id', 'company_id'])->on('journal_entries')->restrictOnDelete());

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('journal_entry_id')->index();
            $t->unsignedBigInteger('account_id')->index();
            $t->decimal('debit', 18, 3)->default(0);
            $t->decimal('credit', 18, 3)->default(0);
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedBigInteger('vendor_id')->nullable()->index();
            $t->string('description')->nullable();
            foreach (['journal_entry_id' => 'journal_entries', 'account_id' => 'accounts', 'customer_id' => 'customers', 'vendor_id' => 'vendors'] as $column => $table) {
                $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->restrictOnDelete();
            }
        });

        // The accounting rules live in the database too, so no future code path can break them.
        DB::unprepared(<<<'SQL'
            ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_one_side
                CHECK (debit >= 0 AND credit >= 0 AND (debit = 0) <> (credit = 0));

            CREATE FUNCTION journal_is_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE entry bigint; totals record;
            BEGIN
                entry := CASE WHEN TG_TABLE_NAME = 'journal_entries' THEN (to_jsonb(NEW)->>'id')::bigint ELSE (to_jsonb(NEW)->>'journal_entry_id')::bigint END;
                SELECT count(*) AS lines, COALESCE(sum(debit), 0) AS debit, COALESCE(sum(credit), 0) AS credit INTO totals FROM journal_lines WHERE journal_entry_id = entry;
                IF totals.lines < 2 OR totals.debit <> totals.credit THEN
                    RAISE EXCEPTION 'Journal entry % is not balanced (debit %, credit %)', entry, totals.debit, totals.credit;
                END IF;
                RETURN NULL;
            END $$;
            -- Checked when the transaction commits, once all the lines are in place.
            CREATE CONSTRAINT TRIGGER journal_entries_balanced AFTER INSERT ON journal_entries DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION journal_is_balanced();
            CREATE CONSTRAINT TRIGGER journal_lines_balanced AFTER INSERT ON journal_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION journal_is_balanced();

            CREATE FUNCTION journal_is_permanent() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Posted journal entries cannot be changed or deleted. Post a reversal instead.';
            END $$;
            CREATE TRIGGER journal_entries_permanent BEFORE UPDATE OR DELETE ON journal_entries FOR EACH ROW EXECUTE FUNCTION journal_is_permanent();
            CREATE TRIGGER journal_lines_permanent BEFORE UPDATE OR DELETE ON journal_lines FOR EACH ROW EXECUTE FUNCTION journal_is_permanent();
        SQL);
    }

    public function down(): void
    {
        foreach (['journal_lines', 'journal_entries', 'accounts'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS journal_is_balanced(); DROP FUNCTION IF EXISTS journal_is_permanent();');
    }
};
