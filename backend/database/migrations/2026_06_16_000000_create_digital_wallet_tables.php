<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Create custom PostgreSQL types/enums (drop first to support migrate:fresh)
        DB::statement("DROP TYPE IF EXISTS wallet_type CASCADE");
        DB::statement("CREATE TYPE wallet_type AS ENUM ('USER', 'SYSTEM')");
        
        DB::statement("DROP TYPE IF EXISTS wallet_status CASCADE");
        DB::statement("CREATE TYPE wallet_status AS ENUM ('ACTIVE', 'FROZEN', 'CLOSED')");
        
        DB::statement("DROP TYPE IF EXISTS transaction_type CASCADE");
        DB::statement("CREATE TYPE transaction_type AS ENUM ('DEPOSIT', 'WITHDRAWAL', 'TRANSFER', 'REFUND')");
        
        DB::statement("DROP TYPE IF EXISTS transaction_status CASCADE");
        DB::statement("CREATE TYPE transaction_status AS ENUM ('PENDING', 'PROCESSING', 'COMPLETED', 'FAILED', 'REVERSED')");
        
        DB::statement("DROP TYPE IF EXISTS ledger_direction CASCADE");
        DB::statement("CREATE TYPE ledger_direction AS ENUM ('DEBIT', 'CREDIT')");
        
        DB::statement("DROP TYPE IF EXISTS kyc_status CASCADE");
        DB::statement("CREATE TYPE kyc_status AS ENUM ('PENDING', 'APPROVED', 'REJECTED')");
        
        DB::statement("DROP TYPE IF EXISTS id_document_type CASCADE");
        DB::statement("CREATE TYPE id_document_type AS ENUM ('PASSPORT', 'NATIONAL_ID', 'DRIVING_LICENSE')");

        // 2. Create wallets table
        DB::statement("
            CREATE TABLE wallets (
                id UUID PRIMARY KEY,
                user_id UUID UNIQUE,
                type wallet_type NOT NULL DEFAULT 'USER',
                balance NUMERIC(20, 4) NOT NULL DEFAULT 0.0000,
                currency CHAR(3) NOT NULL DEFAULT 'USD',
                status wallet_status NOT NULL DEFAULT 'ACTIVE',
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_wallets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT chk_wallet_owner CHECK (
                    (type = 'USER' AND user_id IS NOT NULL) OR 
                    (type = 'SYSTEM' AND user_id IS NULL)
                ),
                CONSTRAINT chk_wallets_balance CHECK (
                    (type = 'SYSTEM') OR (balance >= 0.0000)
                )
            )
        ");

        // 3. Create kyc_verifications table
        DB::statement("
            CREATE TABLE kyc_verifications (
                id UUID PRIMARY KEY,
                user_id UUID NOT NULL,
                document_type id_document_type NOT NULL,
                document_number VARCHAR(100) NOT NULL,
                document_url VARCHAR(512) NOT NULL,
                status kyc_status NOT NULL DEFAULT 'PENDING',
                rejection_reason TEXT,
                verified_at TIMESTAMP WITH TIME ZONE,
                verified_by UUID,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_kyc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_kyc_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT chk_kyc_rejection CHECK (
                    (status = 'REJECTED' AND rejection_reason IS NOT NULL) OR 
                    (status <> 'REJECTED')
                )
            )
        ");

        // 4. Create transaction_limits table
        DB::statement("
            CREATE TABLE transaction_limits (
                id UUID PRIMARY KEY,
                user_id UUID UNIQUE,
                daily_limit NUMERIC(20, 4) NOT NULL DEFAULT 5000.0000,
                monthly_limit NUMERIC(20, 4) NOT NULL DEFAULT 25000.0000,
                currency CHAR(3) NOT NULL DEFAULT 'USD',
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_limits_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        // 5. Create transactions table
        DB::statement("
            CREATE TABLE transactions (
                id UUID PRIMARY KEY,
                reference_number VARCHAR(100) UNIQUE NOT NULL,
                type transaction_type NOT NULL,
                status transaction_status NOT NULL DEFAULT 'PENDING',
                amount NUMERIC(20, 4) NOT NULL,
                currency CHAR(3) NOT NULL,
                description TEXT,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT chk_transaction_amount CHECK (amount > 0.0000)
            )
        ");

        // 6. Create ledger_entries table
        DB::statement("
            CREATE TABLE ledger_entries (
                id UUID PRIMARY KEY,
                transaction_id UUID NOT NULL,
                wallet_id UUID NOT NULL,
                direction ledger_direction NOT NULL,
                amount NUMERIC(20, 4) NOT NULL,
                balance_after NUMERIC(20, 4) NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_ledger_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_ledger_wallet FOREIGN KEY (wallet_id) REFERENCES wallets(id) ON DELETE RESTRICT,
                CONSTRAINT chk_ledger_amount CHECK (amount > 0.0000)
            )
        ");

        // 7. Create audit_logs table
        DB::statement("
            CREATE TABLE audit_logs (
                id UUID PRIMARY KEY,
                user_id UUID,
                event_type VARCHAR(100) NOT NULL,
                ip_address INET,
                user_agent TEXT,
                old_values JSONB,
                new_values JSONB,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        // 8. Create notifications table
        DB::statement("
            CREATE TABLE notifications (
                id UUID PRIMARY KEY,
                user_id UUID NOT NULL,
                title VARCHAR(255) NOT NULL,
                body TEXT NOT NULL,
                type VARCHAR(50) NOT NULL,
                read_at TIMESTAMP WITH TIME ZONE,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        // 9. Indexes Strategy
        DB::statement("CREATE INDEX idx_kyc_user_status_date ON kyc_verifications (user_id, status, created_at DESC)");
        DB::statement("CREATE INDEX idx_transactions_reference ON transactions (reference_number)");
        DB::statement("CREATE INDEX idx_ledger_wallet_date ON ledger_entries (wallet_id, created_at DESC)");
        DB::statement("CREATE INDEX idx_notifications_user_unread ON notifications (user_id) WHERE read_at IS NULL");
        DB::statement("CREATE INDEX idx_audit_logs_event_user ON audit_logs (event_type, user_id, created_at DESC)");

        // 10. PostgreSQL Triggers for Immutability
        DB::statement("
            CREATE OR REPLACE FUNCTION prevent_modification()
            RETURNS TRIGGER AS $$
            BEGIN
                RAISE EXCEPTION 'Table % is immutable. Direct updates or deletions are rejected.', TG_TABLE_NAME;
            END;
            $$ LANGUAGE plpgsql;
        ");

        DB::statement("
            CREATE TRIGGER trg_immutable_ledger_entries
                BEFORE UPDATE OR DELETE ON ledger_entries
                FOR EACH ROW
                EXECUTE FUNCTION prevent_modification();
        ");

        DB::statement("
            CREATE TRIGGER trg_immutable_audit_logs
                BEFORE UPDATE OR DELETE ON audit_logs
                FOR EACH ROW
                EXECUTE FUNCTION prevent_modification();
        ");

        // 11. PostgreSQL Trigger for Double-Entry Balanced Verification
        DB::statement("
            CREATE OR REPLACE FUNCTION verify_transaction_balance() 
            RETURNS TRIGGER AS $$
            DECLARE
                debit_sum NUMERIC(20, 4);
                credit_sum NUMERIC(20, 4);
            BEGIN
                IF NEW.status = 'COMPLETED' THEN
                    SELECT COALESCE(SUM(amount), 0) INTO debit_sum 
                    FROM ledger_entries 
                    WHERE transaction_id = NEW.id AND direction = 'DEBIT';

                    SELECT COALESCE(SUM(amount), 0) INTO credit_sum 
                    FROM ledger_entries 
                    WHERE transaction_id = NEW.id AND direction = 'CREDIT';

                    IF debit_sum = 0 THEN
                        RAISE EXCEPTION 'Transaction % has no ledger entries.', NEW.id;
                    END IF;

                    IF debit_sum <> credit_sum THEN
                        RAISE EXCEPTION 'Unbalanced entries for transaction %. Debits: %, Credits: %', 
                            NEW.id, debit_sum, credit_sum;
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        ");

        DB::statement("
            CREATE TRIGGER trg_verify_transaction_balance
                AFTER UPDATE OF status ON transactions
                FOR EACH ROW
                WHEN (NEW.status = 'COMPLETED')
                EXECUTE FUNCTION verify_transaction_balance();
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Drop Triggers
        DB::statement("DROP TRIGGER IF EXISTS trg_verify_transaction_balance ON transactions");
        DB::statement("DROP TRIGGER IF EXISTS trg_immutable_audit_logs ON audit_logs");
        DB::statement("DROP TRIGGER IF EXISTS trg_immutable_ledger_entries ON ledger_entries");

        // Drop Trigger Functions
        DB::statement("DROP FUNCTION IF EXISTS verify_transaction_balance()");
        DB::statement("DROP FUNCTION IF EXISTS prevent_modification()");

        // Drop Tables (respect foreign key dependencies)
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('transaction_limits');
        Schema::dropIfExists('kyc_verifications');
        Schema::dropIfExists('wallets');

        // Drop Custom PostgreSQL Types
        DB::statement("DROP TYPE IF EXISTS id_document_type");
        DB::statement("DROP TYPE IF EXISTS kyc_status");
        DB::statement("DROP TYPE IF EXISTS ledger_direction");
        DB::statement("DROP TYPE IF EXISTS transaction_status");
        DB::statement("DROP TYPE IF EXISTS transaction_type");
        DB::statement("DROP TYPE IF EXISTS wallet_status");
        DB::statement("DROP TYPE IF EXISTS wallet_type");
    }
};
