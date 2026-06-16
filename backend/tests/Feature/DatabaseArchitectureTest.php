<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use App\Models\Transaction;
use App\Models\LedgerEntry;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseArchitectureTest extends TestCase
{
    use DatabaseTransactions;

    private User $userA;
    private User $userB;
    private Wallet $walletA;
    private Wallet $walletB;
    private Wallet $systemClearingWallet;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Create two users
        $this->userA = User::create([
            'email' => 'user_a_' . Str::random(5) . '@example.com',
            'first_name' => 'Alice',
            'last_name' => 'Smith',
            'password' => bcrypt('password123'),
            'status' => 'ACTIVE',
        ]);

        $this->userB = User::create([
            'email' => 'user_b_' . Str::random(5) . '@example.com',
            'first_name' => 'Bob',
            'last_name' => 'Jones',
            'password' => bcrypt('password123'),
            'status' => 'ACTIVE',
        ]);

        // 2. Create wallets
        $this->walletA = Wallet::create([
            'user_id' => $this->userA->id,
            'type' => 'USER',
            'balance' => 1000.0000,
            'currency' => 'USD',
            'status' => 'ACTIVE',
        ]);

        $this->walletB = Wallet::create([
            'user_id' => $this->userB->id,
            'type' => 'USER',
            'balance' => 500.0000,
            'currency' => 'USD',
            'status' => 'ACTIVE',
        ]);

        // 3. Create a system clearing wallet
        $this->systemClearingWallet = Wallet::create([
            'user_id' => null,
            'type' => 'SYSTEM',
            'balance' => 0.0000,
            'currency' => 'USD',
            'status' => 'ACTIVE',
        ]);
    }

    /**
     * Test that user wallet balance cannot drop below zero.
     */
    public function test_wallet_overdraft_prevention_constraint(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_wallets_balance/i');

        // Force balance to a negative value violating database check constraint
        $this->walletA->update(['balance' => -100.0000]);
    }

    /**
     * Test that ledger entries cannot be updated.
     */
    public function test_ledger_entries_cannot_be_updated(): void
    {
        $transaction = Transaction::create([
            'reference_number' => 'REF_' . Str::random(10),
            'type' => 'DEPOSIT',
            'status' => 'PENDING',
            'amount' => 100.0000,
            'currency' => 'USD',
        ]);

        $entry = LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'wallet_id' => $this->walletA->id,
            'direction' => 'CREDIT',
            'amount' => 100.0000,
            'balance_after' => 1100.0000,
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/immutable/i');

        $entry->update(['amount' => 200.0000]);
    }

    /**
     * Test that ledger entries cannot be deleted.
     */
    public function test_ledger_entries_cannot_be_deleted(): void
    {
        $transaction = Transaction::create([
            'reference_number' => 'REF_' . Str::random(10),
            'type' => 'DEPOSIT',
            'status' => 'PENDING',
            'amount' => 100.0000,
            'currency' => 'USD',
        ]);

        $entry = LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'wallet_id' => $this->walletA->id,
            'direction' => 'CREDIT',
            'amount' => 100.0000,
            'balance_after' => 1100.0000,
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/immutable/i');

        $entry->delete();
    }

    /**
     * Test that audit logs cannot be updated.
     */
    public function test_audit_logs_cannot_be_updated(): void
    {
        $log = AuditLog::create([
            'user_id' => $this->userA->id,
            'event_type' => 'user.login',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0',
            'old_values' => null,
            'new_values' => ['status' => 'ACTIVE'],
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/immutable/i');

        $log->update(['event_type' => 'user.hacked']);
    }

    /**
     * Test that audit logs cannot be deleted.
     */
    public function test_audit_logs_cannot_be_deleted(): void
    {
        $log = AuditLog::create([
            'user_id' => $this->userA->id,
            'event_type' => 'user.login',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0',
            'old_values' => null,
            'new_values' => ['status' => 'ACTIVE'],
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/immutable/i');

        $log->delete();
    }

    /**
     * Test that completing a transaction with no ledger entries is rejected.
     */
    public function test_transaction_completion_requires_ledger_entries(): void
    {
        $transaction = Transaction::create([
            'reference_number' => 'REF_' . Str::random(10),
            'type' => 'TRANSFER',
            'status' => 'PENDING',
            'amount' => 100.0000,
            'currency' => 'USD',
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/has no ledger entries/i');

        // Transitioning status to COMPLETED should trigger verification function
        $transaction->update(['status' => 'COMPLETED']);
    }

    /**
     * Test that completing an unbalanced transaction is rejected.
     */
    public function test_transaction_completion_rejects_unbalanced_entries(): void
    {
        $transaction = Transaction::create([
            'reference_number' => 'REF_' . Str::random(10),
            'type' => 'TRANSFER',
            'status' => 'PENDING',
            'amount' => 100.0000,
            'currency' => 'USD',
        ]);

        // Create unbalanced ledger entries (DEBIT $100 vs CREDIT $90)
        LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'wallet_id' => $this->walletA->id,
            'direction' => 'DEBIT',
            'amount' => 100.0000,
            'balance_after' => 900.0000,
        ]);

        LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'wallet_id' => $this->walletB->id,
            'direction' => 'CREDIT',
            'amount' => 90.0000, // Unbalanced amount
            'balance_after' => 590.0000,
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/Unbalanced entries for transaction/i');

        // Trigger balance validation trigger
        $transaction->update(['status' => 'COMPLETED']);
    }

    /**
     * Test that a balanced transaction succeeds.
     */
    public function test_balanced_transaction_completion_succeeds(): void
    {
        $transaction = Transaction::create([
            'reference_number' => 'REF_' . Str::random(10),
            'type' => 'TRANSFER',
            'status' => 'PENDING',
            'amount' => 100.0000,
            'currency' => 'USD',
        ]);

        // Create balanced ledger entries (DEBIT $100 and CREDIT $100)
        LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'wallet_id' => $this->walletA->id,
            'direction' => 'DEBIT',
            'amount' => 100.0000,
            'balance_after' => 900.0000,
        ]);

        LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'wallet_id' => $this->walletB->id,
            'direction' => 'CREDIT',
            'amount' => 100.0000,
            'balance_after' => 600.0000,
        ]);

        // Update balances in Wallets (normally done in code inside transaction block)
        $this->walletA->update(['balance' => 900.0000]);
        $this->walletB->update(['balance' => 600.0000]);

        // Try transitioning status to COMPLETED
        $transaction->update(['status' => 'COMPLETED']);

        $this->assertEquals('COMPLETED', $transaction->fresh()->status);
        $this->assertEquals(900.0000, $this->walletA->fresh()->balance);
        $this->assertEquals(600.0000, $this->walletB->fresh()->balance);
    }
}
