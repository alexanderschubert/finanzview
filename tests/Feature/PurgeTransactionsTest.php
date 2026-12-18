<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CreditCard;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurgeTransactionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Account $giro;
    private Account $amex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_active' => true]);
        $this->giro = $this->account('Giro');
        $this->amex = $this->account('AMEX', ['type' => 'credit_card']);
    }

    private function account(string $name, array $attrs = [], ?User $user = null): Account
    {
        return Account::create(array_merge([
            'user_id' => ($user ?? $this->user)->id, 'name' => $name, 'type' => 'checking',
            'currency' => 'EUR', 'opening_balance' => 100, 'is_active' => true,
        ], $attrs));
    }

    private function book(Account $account, array $attrs = []): Transaction
    {
        return Transaction::create(array_merge([
            'user_id' => $account->user_id, 'account_id' => $account->id, 'type' => 'expense',
            'amount' => 10, 'transaction_date' => '2026-11-01', 'description' => 'x',
        ], $attrs));
    }

    public function test_account_purge_needs_the_name_and_deletes_only_that_accounts_transactions_for_good(): void
    {
        $this->book($this->amex, ['external_id' => 'a1']);
        $this->book($this->amex, ['external_id' => 'a2']);
        $this->book($this->amex, ['external_id' => 'a3'])->delete(); // schon (weich) gelöscht
        $payment = $this->book($this->giro, ['type' => 'transfer', 'transfer_account_id' => $this->amex->id]);
        $own = $this->book($this->giro);

        $this->actingAs($this->user)->post(route('accounts.purge-transactions', $this->amex), ['confirm' => 'Visa'])
            ->assertSessionHasErrors('confirm');
        $this->assertSame(3, Transaction::withTrashed()->where('account_id', $this->amex->id)->count());

        $this->actingAs($this->user)->post(route('accounts.purge-transactions', $this->amex), ['confirm' => ' amex '])
            ->assertRedirect(route('accounts.edit', $this->amex))
            ->assertSessionHas('success');

        $this->assertSame(0, Transaction::withTrashed()->where('account_id', $this->amex->id)->count());
        $this->assertNotNull(Transaction::find($payment->id));
        $this->assertNotNull(Transaction::find($own->id));
        $this->assertNotNull(Account::find($this->amex->id));
        $this->assertEquals(100.0, (float) $this->amex->fresh()->opening_balance);
    }

    public function test_other_users_cannot_purge_an_account(): void
    {
        $this->book($this->amex);
        $other = User::factory()->create(['is_active' => true]);

        $this->actingAs($other)->post(route('accounts.purge-transactions', $this->amex), ['confirm' => 'AMEX'])->assertForbidden();
        $this->assertSame(1, Transaction::where('account_id', $this->amex->id)->count());
    }

    public function test_credit_card_purge_includes_the_card_account(): void
    {
        $visa = $this->account('VISA Konto', ['type' => 'credit_card']);
        $card = CreditCard::create([
            'user_id' => $this->user->id, 'name' => 'VISA', 'card_account_id' => $visa->id, 'account_id' => $this->giro->id, 'is_active' => true,
        ]);
        $this->book($visa);
        $this->book($this->giro, ['credit_card_id' => $card->id]);
        $keep = $this->book($this->giro);

        $this->actingAs($this->user)->post(route('credit-cards.purge-transactions', $card), ['confirm' => 'nein'])
            ->assertSessionHasErrors('confirm');
        $this->actingAs($this->user)->post(route('credit-cards.purge-transactions', $card), ['confirm' => 'VISA'])
            ->assertRedirect();

        $this->assertSame([$keep->id], Transaction::withTrashed()->pluck('id')->all());
    }

    public function test_edit_pages_show_the_danger_section_with_the_count(): void
    {
        $this->book($this->amex);
        $this->book($this->amex);

        $this->actingAs($this->user)->get(route('accounts.edit', $this->amex))
            ->assertOk()
            ->assertSee('Alle Buchungen löschen')
            ->assertSee('2 Buchungen');
    }
}
