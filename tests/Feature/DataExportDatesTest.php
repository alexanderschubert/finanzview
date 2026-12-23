<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Datumsfelder dürfen sich durch Backup und Wiederherstellung nicht verschieben.
 */
class DataExportDatesTest extends TestCase
{
    use RefreshDatabase;

    private const DATES = [
        'transactions' => [['transaction_date' => '2026-01-01'], ['transaction_date' => '2026-07-01'], ['transaction_date' => '2026-12-19']],
        'budgets' => [['start_date' => '2026-12-01', 'end_date' => '2026-12-31']],
        'recurring_transactions' => [['next_date' => '2027-01-01', 'end_date' => '2027-12-01']],
        'credit_card_statements' => [['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'due_date' => '2026-12-05']],
        'loans' => [['start_date' => '2026-01-01', 'end_date' => '2026-10-01']],
        'loan_payments' => [['due_date' => '2026-01-01', 'paid_date' => '2026-01-02']],
    ];

    public function test_export_writes_plain_days(): void
    {
        $payload = json_decode($this->export($this->createOwner()), true);

        $this->assertSame(self::DATES, $this->datesIn($payload));
    }

    public function test_restore_keeps_all_days(): void
    {
        $content = $this->export($this->createOwner());
        $target = User::factory()->create(['is_active' => true]);

        $this->restore($target, $content);

        $this->assertSame(self::DATES, $this->datesOf($target));
    }

    /**
     * Backups vor der Korrektur: Mitternacht in Berlin als UTC-Zeitstempel.
     */
    public function test_restore_of_old_backup_with_utc_timestamps_keeps_all_days(): void
    {
        $payload = json_decode($this->export($this->createOwner()), true);

        array_walk_recursive($payload, function (&$value, $key) {
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && $key !== 'month') {
                $value = \Carbon\Carbon::parse($value, 'Europe/Berlin')->toJSON();
            }
        });

        $this->assertSame('2025-12-31T23:00:00.000000Z', $payload['transactions'][0]['transaction_date']);
        $this->assertSame('2026-06-30T22:00:00.000000Z', $payload['transactions'][1]['transaction_date']);

        $target = User::factory()->create(['is_active' => true]);
        $this->restore($target, json_encode($payload));

        $this->assertSame(self::DATES, $this->datesOf($target));
    }

    public function test_restore_into_the_same_user_adds_nothing(): void
    {
        $owner = $this->createOwner();

        $this->restore($owner, $this->export($owner));

        $this->assertSame(self::DATES, $this->datesOf($owner));
    }

    private function createOwner(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $own = ['user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()];
        $times = ['created_at' => now(), 'updated_at' => now()];

        $account = DB::table('accounts')->insertGetId(['name' => 'Girokonto', 'type' => 'checking'] + $own);
        $card = DB::table('credit_cards')->insertGetId(['name' => 'Karte', 'account_id' => $account] + $own);

        foreach (self::DATES['transactions'] as $index => $dates) {
            DB::table('transactions')->insert($dates + ['account_id' => $account, 'type' => 'expense', 'amount' => 1, 'description' => "Buchung {$index}"] + $own);
        }

        DB::table('budgets')->insert(self::DATES['budgets'][0] + ['name' => 'Budget', 'amount' => 1] + $own);
        DB::table('recurring_transactions')->insert(self::DATES['recurring_transactions'][0]
            + ['account_id' => $account, 'description' => 'Abo', 'amount' => 1, 'type' => 'expense'] + $own);
        DB::table('credit_card_statements')->insert(self::DATES['credit_card_statements'][0]
            + ['credit_card_id' => $card, 'amount' => 1, 'status' => 'open'] + $times);

        $loan = DB::table('loans')->insertGetId(self::DATES['loans'][0] + ['name' => 'Kredit', 'principal_amount' => 100, 'installment_amount' => 10] + $own);
        DB::table('loan_payments')->insert(self::DATES['loan_payments'][0]
            + ['loan_id' => $loan, 'installment_number' => 1, 'amount' => 10, 'status' => 'paid', 'payment_type' => 'regular'] + $times);

        return $user;
    }

    /** Datumsfelder in der Datenbank, in der Reihenfolge der Anlage. */
    private function datesOf(User $user): array
    {
        $parents = [
            'credit_card_statements' => ['credit_card_id', 'credit_cards'],
            'loan_payments' => ['loan_id', 'loans'],
        ];
        $result = [];

        foreach (self::DATES as $table => $rows) {
            $query = DB::table($table)->orderBy('id');

            if (isset($parents[$table])) {
                [$key, $parent] = $parents[$table];
                $query->whereIn($key, DB::table($parent)->where('user_id', $user->id)->pluck('id'));
            } else {
                $query->where('user_id', $user->id);
            }

            $result[$table] = $query->get(array_keys($rows[0]))->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    /** Dieselben Felder im Backup. */
    private function datesIn(array $payload): array
    {
        $payload['credit_card_statements'] = $payload['credit_cards'][0]['statements'];
        $payload['loan_payments'] = $payload['loans'][0]['payments'];

        return collect(self::DATES)->map(fn ($rows, $key) => array_map(
            fn ($row) => array_intersect_key($row, $rows[0]),
            $payload[$key]
        ))->all();
    }

    private function export(User $user): string
    {
        return $this->actingAs($user)->post(route('settings.data-export.json'))->assertOk()->getContent();
    }

    private function restore(User $user, string $content): void
    {
        $this->actingAs($user)
            ->post(route('settings.data-export.import'), ['backup' => UploadedFile::fake()->createWithContent('backup.json', $content)])
            ->assertOk();

        $token = session('finanzview_import_token');

        $this->withSession(['finanzview_import_token' => $token])
            ->actingAs($user)
            ->post(route('settings.data-export.import.restore'), ['token' => $token, 'confirm' => '1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.data-export'));
    }
}
