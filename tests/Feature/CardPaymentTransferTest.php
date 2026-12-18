<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CreditCard;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CardPaymentTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $giro;
    private Account $amex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_active' => true]);
        $this->giro = $this->account('Giro', 'checking');
        $this->amex = $this->account('AMEX', 'credit_card');
    }

    private function account(string $name, string $type): Account
    {
        return Account::create([
            'user_id' => $this->user->id, 'name' => $name, 'type' => $type,
            'currency' => 'EUR', 'opening_balance' => 0, 'is_active' => true,
        ]);
    }

    private function book(Account $account, string $type, float $amount, string $date, string $text): Transaction
    {
        return Transaction::create([
            'user_id' => $this->user->id, 'account_id' => $account->id, 'type' => $type,
            'amount' => $amount, 'transaction_date' => $date, 'description' => $text,
        ]);
    }

    public function test_card_payment_line_is_merged_with_the_giro_debit_into_one_transfer(): void
    {
        $debit = $this->book($this->giro, 'expense', 546.18, '2026-11-10', 'AMERICAN EXPRESS Abrechnung');
        $payment = $this->book($this->amex, 'income', 546.18, '2026-11-10', 'ZAHLUNG/ÜBERWEISUNG ERHALTEN BESTEN DANK');

        $this->assertSame(1, app(TransferMatcher::class)->autoMergeCardPayments($this->user->id));

        $debit->refresh();
        $this->assertSame('transfer', $debit->type);
        $this->assertSame($this->amex->id, $debit->transfer_account_id);
        $this->assertNull(Transaction::find($payment->id));
        $this->assertEquals(546.18, $this->amex->fresh()->current_balance);
        $this->assertEquals(-546.18, $this->giro->fresh()->current_balance);
    }

    public function test_it_waits_while_the_giro_debit_is_missing_and_ignores_other_income(): void
    {
        $this->book($this->amex, 'income', 100.00, '2026-11-10', 'ZAHLUNG/ÜBERWEISUNG ERHALTEN BESTEN DANK');
        $this->book($this->amex, 'income', 25.00, '2026-11-11', 'Erstattung Händler');
        $this->book($this->giro, 'expense', 25.00, '2026-11-11', 'Gutschrift gleicher Betrag');

        $this->assertSame(0, app(TransferMatcher::class)->autoMergeCardPayments($this->user->id));
        $this->assertSame(0, Transaction::where('type', 'transfer')->count());

        // Abbuchung kommt später dazu: jetzt wird verbunden.
        $this->book($this->giro, 'expense', 100.00, '2026-11-10', 'AMEX');
        $this->assertSame(1, app(TransferMatcher::class)->autoMergeCardPayments($this->user->id));
    }

    public function test_card_account_of_a_credit_card_counts_even_if_its_type_is_not_credit_card(): void
    {
        $visa = $this->account('VISA Konto', 'checking');
        CreditCard::create(['user_id' => $this->user->id, 'name' => 'VISA', 'card_account_id' => $visa->id, 'account_id' => $this->giro->id, 'is_active' => true]);
        $this->book($this->giro, 'expense', 80.00, '2026-11-09', 'VISA');
        $this->book($visa, 'income', 80.00, '2026-11-10', 'Zahlung erhalten - vielen Dank');

        $this->assertSame(1, app(TransferMatcher::class)->autoMergeCardPayments($this->user->id));
    }

    public function test_visa_collection_text_is_recognized(): void
    {
        $visa = $this->account('VISA', 'credit_card');
        $this->book($this->giro, 'expense', 312.40, '2026-12-04', 'VISA Abbuchung');
        $this->book($visa, 'income', 312.40, '2026-12-04', 'VISA NR. 420804XXXXXX0720 EINZUG DES RECHNUNGSB 04.12');

        $this->assertSame(1, app(TransferMatcher::class)->autoMergeCardPayments($this->user->id));
    }
}
