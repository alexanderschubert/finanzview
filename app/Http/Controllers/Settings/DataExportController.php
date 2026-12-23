<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\CategoryRule;
use App\Models\Payee;
use App\Models\PayeeAlias;
use App\Models\PlanGroup;
use App\Models\PlanMonth;
use App\Models\CreditCard;
use App\Models\Loan;
use App\Models\Tag;
use App\Models\Transaction;
use App\Support\BackupDates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DataExportController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return view('settings.data-export', [
            'accounts' => $user->accounts()
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function transactionsCsv(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'account_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();

        $accountId = $validated['account_id'] ?? null;

        if ($accountId !== null) {
            abort_unless(
                $user->accounts()->whereKey($accountId)->exists(),
                403
            );
        }

        $query = Transaction::query()
            ->where('user_id', $user->id)
            ->with([
                'account',
                'category',
                'recurringTransaction',
            ])
            ->orderBy('transaction_date')
            ->orderBy('id');

        if (!empty($validated['date_from'])) {
            $query->whereDate(
                'transaction_date',
                '>=',
                $validated['date_from']
            );
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate(
                'transaction_date',
                '<=',
                $validated['date_to']
            );
        }

        if ($accountId !== null) {
            $query->where('account_id', $accountId);
        }

        $filename = 'finanzview-transaktionen-' .
            now()->format('Y-m-d_H-i-s') .
            '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM für Excel
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, \App\Support\CsvCell::row([
                'ID',
                'Datum',
                'Typ',
                'Betrag',
                'Konto',
                'Kategorie',
                'Händler',
                'Beschreibung',
                'Referenz',
                'Notizen',
                'Status',
                'Wiederkehrend',
                'Wiederkehrende Buchung',
            ]), ';');

            $query->chunk(500, function ($transactions) use ($handle) {
                foreach ($transactions as $transaction) {
                    fputcsv($handle, \App\Support\CsvCell::row([
                        $transaction->id,
                        $transaction->transaction_date instanceof \DateTimeInterface
                            ? $transaction->transaction_date->format('Y-m-d')
                            : (string) $transaction->transaction_date,
                        $transaction->type,
                        $transaction->amount,
                        $transaction->account?->name,
                        $transaction->category?->display_name,
                        $transaction->merchant,
                        $transaction->description,
                        $transaction->reference,
                        $transaction->notes,
                        $transaction->is_pending ? 'Ausstehend' : 'Gebucht',
                        $transaction->is_recurring ? 'Ja' : 'Nein',
                        $transaction->recurringTransaction?->description,
                    ]), ';');
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function json(Request $request): Response
    {
        $user = $request->user();

        /*
         * Gelöschte (soft-deleted) Konten werden mit exportiert,
         * da ihre Transaktionen erhalten bleiben und sonst beim
         * Restore auf ein unbekanntes Konto verweisen würden.
         */
        $accounts = $user->accounts()
            ->withTrashed()
            ->get()
            ->map(fn ($item) => $item->only([
                'id',
                'name',
                'institution',
                'provider_id',
                'type',
                'currency',
                'opening_balance',
                'credit_limit',
                'iban',
                'account_number',
                'color',
                'icon',
                'notes',
                'include_in_total',
                'is_active',
                'deleted_at',
            ]));

        $categories = $user->categories()
            ->get()
            ->map(fn ($item) => $item->only([
                'id',
                'parent_id',
                'name',
                'type',
                'icon',
                'color',
                'description',
                'is_active',
            ]));

        $categoryRules = CategoryRule::query()
            ->where('user_id', $user->id)
            ->get()
            ->map(fn ($item) => $item->only([
                'id',
                'category_id',
                'pattern',
                'match_field',
                'is_active',
            ]));

        $tags = Tag::query()
            ->where('user_id', $user->id)
            ->get()
            ->map(fn ($item) => $item->only([
                'id',
                'name',
                'color',
            ]));

        $payees = Payee::query()
            ->where('user_id', $user->id)
            ->with('aliases')
            ->get()
            ->map(fn (Payee $item) => [
                'name' => $item->name,
                'default_category_id' => $item->default_category_id,
                'aliases' => $item->aliases->pluck('alias')->values()->all(),
            ]);

        $transactions = $user->transactions()
            ->with(['tags', 'payee:id,name'])
            ->get()
            ->map(function ($item) {
                return array_merge(
                    $item->only([
                        'id',
                        'account_id',
                        'transfer_account_id',
                        'credit_card_id',
                        'category_id',
                        'type',
                        'amount',
                        'transaction_date',
                        'description',
                        'merchant',
                        'reference',
                        'notes',
                        'is_pending',
                        'is_recurring',
                        'recurring_transaction_id',
                        'external_id',
                        'transfer_dismissed',
                    ]),
                    [
                        'payee' => $item->payee?->name,
                        'tags' => $item->tags
                            ->map(fn ($tag) => $tag->only([
                                'id',
                                'name',
                                'color',
                            ]))
                            ->values()
                            ->all(),
                    ]
                );
            });

        $budgets = $user->budgets()
            ->with('categories')
            ->get()
            ->map(function ($item) {
                return array_merge(
                    $item->only([
                        'id',
                        'name',
                        'amount',
                        'start_date',
                        'end_date',
                        'period',
                        'is_active',
                        'color',
                        'icon',
                    ]),
                    [
                        'categories' => $item->categories
                            ->map(fn ($category) => $category->only([
                                'id',
                                'name',
                                'type',
                            ]))
                            ->values()
                            ->all(),
                    ]
                );
            });

        $recurringTransactions = $user->recurringTransactions()
            ->get()
            ->map(fn ($item) => $item->only([
                'id',
                'account_id',
                'category_id',
                'description',
                'amount',
                'type',
                'frequency',
                'next_date',
                'end_date',
                'is_active',
            ]));

        $creditCards = $user->creditCards()
            ->with('statements')
            ->get()
            ->map(function ($item) {
                return array_merge(
                    $item->only([
                        'id',
                        'account_id',
                        'card_account_id',
                        'name',
                        'issuer',
                        'provider_id',
                        'last_four',
                        'credit_limit',
                        'billing_day',
                        'payment_due_day',
                        'color',
                        'is_active',
                    ]),
                    // Handwert, nicht der aus dem Kartenkonto berechnete Saldo.
                    ['current_balance' => $item->getRawOriginal('current_balance')],
                    [
                        'statements' => $item->statements
                            ->map(fn ($statement) => $statement->only([
                                'id',
                                'period_start',
                                'period_end',
                                'due_date',
                                'amount',
                                'status',
                            ]))
                            ->values()
                            ->all(),
                    ]
                );
            });

        $loans = $user->loans()
            ->with('payments')
            ->get()
            ->map(function ($item) {
                return array_merge(
                    $item->only([
                        'id',
                        'account_id',
                        'name',
                        'creditor_name',
                        'provider_id',
                        'creditor_icon',
                        'creditor_color',
                        'principal_amount',
                        'paid_amount',
                        'interest_rate',
                        'effective_rate',
                        'installment_amount',
                        'contract_total',
                        'financed_costs',
                        'total_installments',
                        'paid_installments',
                        'start_date',
                        'end_date',
                        'type',
                        'is_active',
                        'notes',
                    ]),
                    [
                        'payments' => $item->payments
                            ->map(fn ($payment) => $payment->only([
                                'id',
                                'transaction_id',
                                'installment_number',
                                'due_date',
                                'amount',
                                'interest_amount',
                                'principal_amount',
                                'remaining_amount',
                                'payment_type',
                                'paid_date',
                                'status',
                            ]))
                            ->values()
                            ->all(),
                    ]
                );
            });

        $dashboardSetting = $user->dashboardSetting?->only([
            'id',
            'widgets',
            'widget_order',
            'display_mode',
        ]);

        $setting = $user->setting?->only([
            'currency',
            'decimal_places',
            'date_format',
            'first_day_of_week',
            'month_start_day',
            'default_account_id',
            'default_category_id',
        ]);

        $planMonths = PlanMonth::query()
            ->where('user_id', $user->id)
            ->with('groups.items')
            ->orderBy('month')
            ->get()
            ->map(fn (PlanMonth $month) => [
                'month' => $month->month->toDateString(),
                'start_balance' => $month->start_balance === null ? null : (float) $month->start_balance,
                'groups' => $month->groups->map(fn (PlanGroup $group) => [
                    'name' => $group->name,
                    'kind' => $group->kind,
                    'icon' => $group->icon,
                    'color' => $group->color,
                    'sort_order' => $group->sort_order,
                    'items' => $group->items->map(fn ($item) => [
                        'name' => $item->name,
                        'amount' => $item->amount,
                        'note' => $item->note,
                        'interval' => $item->interval,
                        'due_day' => $item->due_day,
                        'starts_on' => $item->starts_on?->toDateString(),
                        'ends_on' => $item->ends_on?->toDateString(),
                        'sort_order' => $item->sort_order,
                    ])->values()->all(),
                ])->values()->all(),
            ]);

        $payload = [
            'metadata' => [
                'application' => 'FinanzView',
                'format' => 'finanzview-export',
                'version' => 1,
                'exported_at' => now()->toIso8601String(),
            ],

            'accounts' => $accounts->values()->all(),
            'categories' => $categories->values()->all(),
            'category_rules' => $categoryRules->values()->all(),
            'payees' => $payees->values()->all(),
            'tags' => $tags->values()->all(),
            'transactions' => $transactions->values()->all(),
            'budgets' => $budgets->values()->all(),
            'recurring_transactions' => $recurringTransactions->values()->all(),
            'credit_cards' => $creditCards->values()->all(),
            'loans' => $loans->values()->all(),
            'dashboard_settings' => $dashboardSetting,
            'settings' => $setting,
            'plan_months' => $planMonths->values()->all(),
        ];

        $filename = 'finanzview-backup-' .
            now()->format('Y-m-d_H-i-s') .
            '.json';

        return response(
            json_encode(
                BackupDates::normalize($payload),
                JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ),
            200,
            [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Disposition' =>
                    'attachment; filename="' . $filename . '"',
            ]
        );
    }


    /**
     * Upload eines JSON-Backups und Anzeige der Vorschau.
     */
    public function importPreview(Request $request)
    {
        $request->validate([
            'backup' => [
                'required',
                'file',
                'max:20480',
            ],
        ]);

        $file = $request->file('backup');

        try {
            $content = $file->get();

            if ($content === false || trim($content) === '') {
                throw new \RuntimeException('Die Backup-Datei ist leer.');
            }

            $payload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'backup' => 'Die Datei enthält kein gültiges JSON-Backup.',
            ]);
        }

        $this->validateBackupPayload($payload);

        $token = (string) Str::uuid();

        Storage::disk('local')->put(
            'imports/' . $token . '.json',
            $content
        );

        $request->session()->put(
            'finanzview_import_token',
            $token
        );

        $counts = $this->backupCounts($payload);

        return view('settings.data-export-import-preview', [
            'metadata' => $payload['metadata'],
            'counts' => $counts,
            'token' => $token,
        ]);
    }


    /**
     * Führt den bestätigten Restore durch.
     */
    public function importRestore(Request $request)
    {
        $request->validate([
            'token' => [
                'required',
                'uuid',
            ],
            'confirm' => [
                'accepted',
            ],
        ]);

        $sessionToken = $request->session()->get('finanzview_import_token');

        abort_unless(
            $sessionToken &&
            hash_equals($sessionToken, $request->input('token')),
            403
        );

        $path = 'imports/' . $sessionToken . '.json';

        abort_unless(
            Storage::disk('local')->exists($path),
            404
        );

        try {
            $content = Storage::disk('local')->get($path);

            $payload = json_decode(
                $content,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $this->validateBackupPayload($payload);

            $result = DB::transaction(function () use ($payload, $request) {
                return $this->restoreBackup(
                    $payload,
                    $request->user()
                );
            }, 3);

        } catch (\Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'backup' =>
                    'Die Wiederherstellung wurde vollständig abgebrochen. ' .
                    'Es wurden keine Änderungen übernommen.',
            ]);
        }

        Storage::disk('local')->delete($path);

        $request->session()->forget('finanzview_import_token');

        return redirect()
            ->route('settings.data-export')
            ->with(
                'success',
                sprintf(
                    'Backup erfolgreich wiederhergestellt: %d Konten, %d Transaktionen, %d Kategorien, %d Regeln, %d Budgets, %d wiederkehrende Buchungen, %d Kreditkarten, %d Kredite und %d Plan-Posten.',
                    $result['accounts'],
                    $result['transactions'],
                    $result['categories'],
                    $result['category_rules'],
                    $result['budgets'],
                    $result['recurring_transactions'],
                    $result['credit_cards'],
                    $result['loans'],
                    $result['plan_items']
                )
            );
    }


    /**
     * Validiert die grundlegende Backup-Struktur.
     */
    private function validateBackupPayload(array $payload): void
    {
        if (!isset($payload['metadata']) || !is_array($payload['metadata'])) {
            throw ValidationException::withMessages([
                'backup' => 'Das Backup enthält keine gültigen Metadaten.',
            ]);
        }

        if (($payload['metadata']['format'] ?? null) !== 'finanzview-export') {
            throw ValidationException::withMessages([
                'backup' => 'Die Datei ist kein gültiges FinanzView-Backup.',
            ]);
        }

        if (($payload['metadata']['version'] ?? null) !== 1) {
            throw ValidationException::withMessages([
                'backup' =>
                    'Die Backup-Version wird von dieser FinanzView-Version nicht unterstützt.',
            ]);
        }

        $arrays = [
            'accounts',
            'categories',
            'tags',
            'transactions',
            'budgets',
            'recurring_transactions',
            'credit_cards',
            'loans',
        ];

        foreach ($arrays as $key) {
            if (!array_key_exists($key, $payload)) {
                throw ValidationException::withMessages([
                    'backup' => "Der Bereich '{$key}' fehlt im Backup.",
                ]);
            }

            if (!is_array($payload[$key])) {
                throw ValidationException::withMessages([
                    'backup' => "Der Bereich '{$key}' ist ungültig.",
                ]);
            }
        }

        // Seit der Empfänger-Verwaltung; ältere Backups enthalten den Bereich nicht.
        if (
            array_key_exists('payees', $payload) &&
            !is_array($payload['payees'])
        ) {
            throw ValidationException::withMessages([
                'backup' => "Der Bereich 'payees' ist ungültig.",
            ]);
        }

        // Seit den Kategorie-Regeln; ältere Backups enthalten den Bereich nicht.
        if (
            array_key_exists('category_rules', $payload) &&
            !is_array($payload['category_rules'])
        ) {
            throw ValidationException::withMessages([
                'backup' => "Der Bereich 'category_rules' ist ungültig.",
            ]);
        }

        // Seit dem Monatsplan bzw. den Einstellungen; ältere Backups enthalten die Bereiche nicht.
        foreach (['plan_months' => 'Monatsplan', 'settings' => 'Einstellungen'] as $key => $label) {
            if (
                array_key_exists($key, $payload) &&
                $payload[$key] !== null &&
                !is_array($payload[$key])
            ) {
                throw ValidationException::withMessages([
                    'backup' => "Der Bereich '{$label}' ist ungültig.",
                ]);
            }
        }

        if (
            array_key_exists('dashboard_settings', $payload) &&
            $payload['dashboard_settings'] !== null &&
            !is_array($payload['dashboard_settings'])
        ) {
            throw ValidationException::withMessages([
                'backup' => 'Die Dashboard-Einstellungen sind ungültig.',
            ]);
        }
    }


    /**
     * Liefert die Anzahl der Datensätze für die Vorschau.
     */
    private function backupCounts(array $payload): array
    {
        $countNested = function (string $key, string $nested): int {
            return collect($payload[$key] ?? [])
                ->sum(
                    fn ($item) =>
                        is_array($item)
                        ? count($item[$nested] ?? [])
                        : 0
                );
        };

        return [
            'accounts' => count($payload['accounts'] ?? []),
            'categories' => count($payload['categories'] ?? []),
            'category_rules' => count($payload['category_rules'] ?? []),
            'payees' => count($payload['payees'] ?? []),
            'tags' => count($payload['tags'] ?? []),
            'transactions' => count($payload['transactions'] ?? []),
            'budgets' => count($payload['budgets'] ?? []),
            'budget_categories' => $countNested('budgets', 'categories'),
            'recurring_transactions' => count(
                $payload['recurring_transactions'] ?? []
            ),
            'credit_cards' => count($payload['credit_cards'] ?? []),
            'credit_card_statements' => $countNested(
                'credit_cards',
                'statements'
            ),
            'loans' => count($payload['loans'] ?? []),
            'loan_payments' => $countNested('loans', 'payments'),
            'dashboard_settings' =>
                !empty($payload['dashboard_settings']) ? 1 : 0,
            'settings' => !empty($payload['settings']) ? 1 : 0,
            'plan_months' => count($payload['plan_months'] ?? []),
            'plan_items' => collect($payload['plan_months'] ?? [])
                ->sum(fn ($month) => is_array($month)
                    ? collect($month['groups'] ?? [])->sum(fn ($group) => is_array($group) ? count($group['items'] ?? []) : 0)
                    : 0),
        ];
    }


    /**
     * Führt den eigentlichen Restore innerhalb einer DB-Transaktion aus.
     *
     * Wichtig:
     * - Es werden niemals user_id-Werte aus dem Backup übernommen.
     * - Primärschlüssel aus dem Backup werden niemals wiederverwendet.
     * - Alle Foreign Keys werden über Mapping-Tabellen auf lokale IDs umgeschrieben.
     */
    private function restoreBackup(array $payload, $user): array
    {
        $payload = BackupDates::normalize($payload);

        $result = [
            'accounts' => 0,
            'categories' => 0,
            'category_rules' => 0,
            'payees' => 0,
            'tags' => 0,
            'transactions' => 0,
            'budgets' => 0,
            'recurring_transactions' => 0,
            'credit_cards' => 0,
            'credit_card_statements' => 0,
            'loans' => 0,
            'loan_payments' => 0,
            'plan_months' => 0,
            'plan_items' => 0,
        ];

        $accountMap = [];
        $categoryMap = [];
        $tagMap = [];
        $recurringMap = [];
        $transactionMap = [];
        $budgetMap = [];
        $creditCardMap = [];
        $loanMap = [];

        /*
         * Bereits in diesem Restore verwendete Transaktions-IDs
         * (als Schlüssel) sowie neu angelegte Transaktionen
         * (Backup-ID => neue ID).
         */
        $matchedTransactionIds = [];
        $newTransactionIds = [];

        /*
         * =========================================================
         * HELPERS
         * =========================================================
         */

        $providerExists = function ($providerId): ?int {
            if (!$providerId) {
                return null;
            }

            return DB::table('financial_providers')
                ->where('id', $providerId)
                ->exists()
                ? (int) $providerId
                : null;
        };

        $isFilled = function ($value): bool {
            return $value !== null && $value !== '';
        };

        /*
         * =========================================================
         * ACCOUNTS
         * =========================================================
         */

        foreach ($payload['accounts'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $existing = null;

            /*
             * IBAN ist die zuverlässigste Zuordnung.
             * Nur suchen, wenn tatsächlich eine IBAN vorhanden ist.
             */
            if ($isFilled($item['iban'] ?? null)) {
                $existing = DB::table('accounts')
                    ->where('user_id', $user->id)
                    ->where('iban', $item['iban'])
                    ->first();
            }

            /*
             * Falls keine IBAN vorhanden ist, verwenden wir
             * Name + Institut + Kontonummer.
             */
            if (!$existing) {
                $query = DB::table('accounts')
                    ->where('user_id', $user->id)
                    ->where('name', $item['name'] ?? '');

                if ($isFilled($item['institution'] ?? null)) {
                    $query->where(
                        'institution',
                        $item['institution']
                    );
                }

                if ($isFilled($item['account_number'] ?? null)) {
                    $query->where(
                        'account_number',
                        $item['account_number']
                    );
                }

                $existing = $query->first();
            }

            if ($existing) {
                $accountMap[$item['id']] = $existing->id;
                continue;
            }

            $newId = DB::table('accounts')->insertGetId([
                'user_id' => $user->id,
                'name' => $item['name'] ?? 'Konto',
                'institution' => $item['institution'] ?? null,
                'provider_id' => $providerExists(
                    $item['provider_id'] ?? null
                ),
                'type' => $item['type'] ?? null,
                'currency' => $item['currency'] ?? 'EUR',
                'opening_balance' => $item['opening_balance'] ?? 0,
                'credit_limit' => $item['credit_limit'] ?? null,
                'iban' => $item['iban'] ?? null,
                'account_number' => $item['account_number'] ?? null,
                'color' => $item['color'] ?? null,
                'icon' => $item['icon'] ?? null,
                'notes' => $item['notes'] ?? null,
                'include_in_total' =>
                    $item['include_in_total'] ?? true,
                'is_active' => $item['is_active'] ?? true,
                /*
                 * Gelöschte Konten bleiben gelöscht.
                 * Ältere Backups enthalten kein deleted_at.
                 */
                'deleted_at' => $isFilled($item['deleted_at'] ?? null)
                    ? \Illuminate\Support\Carbon::parse($item['deleted_at'])
                    : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $accountMap[$item['id']] = $newId;
            $result['accounts']++;
        }

        /*
         * =========================================================
         * CATEGORIES
         * =========================================================
         */

        foreach ($payload['categories'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $existing = DB::table('categories')
                ->where('user_id', $user->id)
                ->where('name', $item['name'] ?? '')
                ->where('type', $item['type'] ?? '')
                ->first();

            if ($existing) {
                $categoryMap[$item['id']] = $existing->id;
                continue;
            }

            $newId = DB::table('categories')->insertGetId([
                'user_id' => $user->id,
                'name' => $item['name'] ?? 'Kategorie',
                'type' => $item['type'] ?? null,
                'icon' => $item['icon'] ?? null,
                'color' => $item['color'] ?? null,
                'description' => $item['description'] ?? null,
                'is_active' => $item['is_active'] ?? true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $categoryMap[$item['id']] = $newId;
            $result['categories']++;
        }

        /*
         * Unterkategorien: erst jetzt zuordnen, weil die übergeordnete
         * Kategorie im Backup auch hinter der Unterkategorie stehen kann.
         * Nur eine Ebene; vorhandene Zuordnungen bleiben unverändert.
         */
        foreach ($payload['categories'] as $item) {
            if (!is_array($item) || empty($item['id']) || empty($item['parent_id'])) {
                continue;
            }

            $childId = $categoryMap[$item['id']] ?? null;
            $parentId = $categoryMap[$item['parent_id']] ?? null;

            if (!$childId || !$parentId || $childId === $parentId) {
                continue;
            }

            $parentIsRoot = DB::table('categories')->where('id', $parentId)->whereNull('parent_id')->exists();
            $childHasChildren = DB::table('categories')->where('parent_id', $childId)->exists();

            if ($parentIsRoot && !$childHasChildren) {
                DB::table('categories')
                    ->where('id', $childId)
                    ->whereNull('parent_id')
                    ->update(['parent_id' => $parentId]);
            }
        }

        /*
         * =========================================================
         * CATEGORY RULES
         * =========================================================
         *
         * Gleiche Regel (Suchbegriff + Kategorie) wird nicht doppelt
         * angelegt. Regeln ohne zugeordnete Kategorie entfallen.
         */

        foreach ($payload['category_rules'] ?? [] as $item) {
            if (!is_array($item) || !$isFilled($item['pattern'] ?? null)) {
                continue;
            }

            $categoryId = $categoryMap[$item['category_id'] ?? 0] ?? null;

            if (!$categoryId) {
                continue;
            }

            $pattern = mb_substr(trim((string) $item['pattern']), 0, 100);

            $exists = DB::table('category_rules')
                ->where('user_id', $user->id)
                ->where('category_id', $categoryId)
                ->where('pattern', $pattern)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('category_rules')->insert([
                'user_id' => $user->id,
                'category_id' => $categoryId,
                'pattern' => $pattern,
                'match_field' => array_key_exists($item['match_field'] ?? '', CategoryRule::FIELDS)
                    ? $item['match_field']
                    : 'any',
                'is_active' => (bool) ($item['is_active'] ?? true),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $result['category_rules']++;
        }

        /*
         * =========================================================
         * PAYEES (Empfänger)
         * =========================================================
         *
         * Vorhandene Empfänger (gleicher Name oder gleiche Schreibweise)
         * werden ergänzt, nicht dupliziert.
         */

        foreach ($payload['payees'] ?? [] as $item) {
            if (!is_array($item) || !$isFilled($item['name'] ?? null)) {
                continue;
            }

            $name = \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish((string) $item['name']), 255, '');
            $key = \App\Services\PayeeService::key($name);
            $categoryId = $categoryMap[$item['default_category_id'] ?? 0] ?? null;

            $existing = PayeeAlias::query()->where('user_id', $user->id)->where('alias_key', $key)->first();

            if ($existing) {
                $payee = $existing->payee;

                if ($categoryId && $payee->default_category_id === null) {
                    $payee->update(['default_category_id' => $categoryId]);
                }
            } else {
                $payee = Payee::create([
                    'user_id' => $user->id,
                    'name' => $name,
                    'default_category_id' => $categoryId,
                ]);

                $payee->aliases()->create(['user_id' => $user->id, 'alias' => $name, 'alias_key' => $key]);
                $result['payees']++;
            }

            foreach ((array) ($item['aliases'] ?? []) as $alias) {
                $alias = \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish((string) $alias), 255, '');
                $aliasKey = \App\Services\PayeeService::key($alias);

                if ($aliasKey === '') {
                    continue;
                }

                PayeeAlias::query()->firstOrCreate(
                    ['user_id' => $user->id, 'alias_key' => $aliasKey],
                    ['payee_id' => $payee->id, 'alias' => $alias]
                );
            }
        }

        /*
         * =========================================================
         * TAGS
         * =========================================================
         */

        foreach ($payload['tags'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $existing = DB::table('tags')
                ->where('user_id', $user->id)
                ->where('name', $item['name'] ?? '')
                ->first();

            if ($existing) {
                $tagMap[$item['id']] = $existing->id;
                continue;
            }

            $newId = DB::table('tags')->insertGetId([
                'user_id' => $user->id,
                'name' => $item['name'] ?? 'Tag',
                'color' => $item['color'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $tagMap[$item['id']] = $newId;
            $result['tags']++;
        }

        /*
         * =========================================================
         * RECURRING TRANSACTIONS
         * =========================================================
         */

        foreach ($payload['recurring_transactions'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $accountId =
                $accountMap[$item['account_id'] ?? 0] ?? null;

            $categoryId =
                $categoryMap[$item['category_id'] ?? 0] ?? null;

            if (!$accountId) {
                throw new \RuntimeException(
                    'Eine wiederkehrende Buchung verweist auf ein unbekanntes Konto.'
                );
            }

            $existing = DB::table('recurring_transactions')
                ->where('user_id', $user->id)
                ->where('account_id', $accountId)
                ->where('description', $item['description'] ?? '')
                ->where('amount', $item['amount'] ?? 0)
                ->where('frequency', $item['frequency'] ?? '')
                ->where('next_date', $item['next_date'] ?? null)
                ->first();

            if ($existing) {
                $recurringMap[$item['id']] = $existing->id;
                continue;
            }

            $newId = DB::table('recurring_transactions')->insertGetId([
                'user_id' => $user->id,
                'account_id' => $accountId,
                'category_id' => $categoryId,
                'description' => $item['description'] ?? '',
                'amount' => $item['amount'] ?? 0,
                'type' => $item['type'] ?? null,
                'frequency' => $item['frequency'] ?? null,
                'next_date' => $item['next_date'] ?? null,
                'end_date' => $item['end_date'] ?? null,
                'is_active' => $item['is_active'] ?? true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $recurringMap[$item['id']] = $newId;
            $result['recurring_transactions']++;
        }

        /*
         * =========================================================
         * TRANSACTIONS
         * =========================================================
         */

        // Empfänger-Zuordnung über Name bzw. Schreibweise (Händlertext).
        $payeeByKey = PayeeAlias::query()->where('user_id', $user->id)->pluck('payee_id', 'alias_key');

        foreach ($payload['transactions'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $accountId =
                $accountMap[$item['account_id'] ?? 0] ?? null;

            $categoryId =
                $categoryMap[$item['category_id'] ?? 0] ?? null;

            $recurringId =
                $recurringMap[
                    $item['recurring_transaction_id'] ?? 0
                ] ?? null;

            if (!$accountId) {
                throw new \RuntimeException(
                    'Eine Transaktion verweist auf ein unbekanntes Konto.'
                );
            }

            /*
             * Zielkonto bei Transfers.
             * Ältere Backups enthalten transfer_account_id nicht.
             */
            $transferAccountId = null;

            if ($isFilled($item['transfer_account_id'] ?? null)) {
                $transferAccountId =
                    $accountMap[$item['transfer_account_id']] ?? null;

                if (!$transferAccountId) {
                    throw new \RuntimeException(
                        'Eine Transaktion verweist auf ein unbekanntes Zielkonto.'
                    );
                }
            }

            $query = DB::table('transactions')
                ->where('user_id', $user->id)
                ->where('account_id', $accountId)
                ->where(
                    'transaction_date',
                    $item['transaction_date'] ?? null
                )
                ->where('type', $item['type'] ?? '')
                ->where('amount', $item['amount'] ?? 0)
                ->where(
                    'description',
                    $item['description'] ?? ''
                );

            if ($isFilled($item['merchant'] ?? null)) {
                $query->where('merchant', $item['merchant']);
            } else {
                $query->whereNull('merchant');
            }

            if ($isFilled($item['reference'] ?? null)) {
                $query->where('reference', $item['reference']);
            } else {
                $query->whereNull('reference');
            }

            if ($transferAccountId) {
                $query->where(
                    'transfer_account_id',
                    $transferAccountId
                );
            } else {
                $query->whereNull('transfer_account_id');
            }

            /*
             * Bereits in diesem Restore zugeordnete Transaktionen
             * ausschließen, damit identische Buchungen (z. B. zwei
             * gleiche Kaffees am selben Tag) nicht zu einer
             * einzigen zusammenfallen.
             */
            if (!empty($matchedTransactionIds)) {
                $query->whereNotIn(
                    'id',
                    array_keys($matchedTransactionIds)
                );
            }

            $existing = $query->orderBy('id')->first();

            $externalId = $isFilled($item['external_id'] ?? null)
                ? mb_substr((string) $item['external_id'], 0, 255)
                : null;

            if ($existing) {
                // Fingerabdruck des CSV-Imports ergänzen, falls er fehlt.
                if ($externalId !== null && $existing->external_id === null) {
                    DB::table('transactions')
                        ->where('id', $existing->id)
                        ->update(['external_id' => $externalId]);
                }

                $transactionMap[$item['id']] = $existing->id;
                $matchedTransactionIds[$existing->id] = true;
                continue;
            }

            $newId = DB::table('transactions')->insertGetId([
                'user_id' => $user->id,
                'account_id' => $accountId,
                'category_id' => $categoryId,
                'type' => $item['type'] ?? null,
                'amount' => $item['amount'] ?? 0,
                'transaction_date' =>
                    $item['transaction_date'] ?? null,
                'description' => $item['description'] ?? null,
                'merchant' => $item['merchant'] ?? null,
                'payee_id' => $payeeByKey[\App\Services\PayeeService::key($item['payee'] ?? null)]
                    ?? $payeeByKey[\App\Services\PayeeService::key($item['merchant'] ?? null)]
                    ?? null,
                'reference' => $item['reference'] ?? null,
                'notes' => $item['notes'] ?? null,
                'is_pending' => $item['is_pending'] ?? false,
                'is_recurring' => $item['is_recurring'] ?? false,
                'recurring_transaction_id' => $recurringId,
                'transfer_account_id' => $transferAccountId,
                'external_id' => $externalId,
                'transfer_dismissed' => (bool) ($item['transfer_dismissed'] ?? false),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $transactionMap[$item['id']] = $newId;
            $matchedTransactionIds[$newId] = true;
            $newTransactionIds[$item['id']] = $newId;
            $result['transactions']++;
        }

        /*
         * =========================================================
         * TRANSACTION TAGS
         * =========================================================
         */

        foreach ($payload['transactions'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $transactionId =
                $transactionMap[$item['id']] ?? null;

            if (!$transactionId) {
                continue;
            }

            foreach (($item['tags'] ?? []) as $tag) {
                if (!is_array($tag)) {
                    continue;
                }

                $tagId =
                    $tagMap[$tag['id'] ?? 0] ?? null;

                if (!$tagId) {
                    continue;
                }

                $inserted = DB::table('transaction_tag')
                    ->insertOrIgnore([
                        'transaction_id' => $transactionId,
                        'tag_id' => $tagId,
                    ]);

                if ($inserted) {
                    /*
                     * Keine eigene result-Kategorie notwendig.
                     * Die Tags selbst werden bereits gezählt.
                     */
                }
            }
        }

        /*
         * =========================================================
         * BUDGETS
         * =========================================================
         */

        foreach ($payload['budgets'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $existing = DB::table('budgets')
                ->where('user_id', $user->id)
                ->where('name', $item['name'] ?? '')
                ->where(
                    'start_date',
                    $item['start_date'] ?? null
                )
                ->where(
                    'end_date',
                    $item['end_date'] ?? null
                )
                ->where('period', $item['period'] ?? '')
                ->first();

            if ($existing) {
                $budgetId = $existing->id;
            } else {
                $budgetId = DB::table('budgets')->insertGetId([
                    'user_id' => $user->id,
                    'name' => $item['name'] ?? 'Budget',
                    'amount' => $item['amount'] ?? 0,
                    'start_date' =>
                        $item['start_date'] ?? null,
                    'end_date' =>
                        $item['end_date'] ?? null,
                    'period' => $item['period'] ?? null,
                    'is_active' =>
                        $item['is_active'] ?? true,
                    'color' => $item['color'] ?? null,
                    'icon' => $item['icon'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $result['budgets']++;
            }

            $budgetMap[$item['id']] = $budgetId;

            /*
             * Budget-Kategorien immer verknüpfen,
             * auch wenn das Budget bereits existiert.
             */
            foreach (($item['categories'] ?? []) as $category) {
                if (!is_array($category)) {
                    continue;
                }

                $categoryId =
                    $categoryMap[$category['id'] ?? 0] ?? null;

                if (!$categoryId) {
                    continue;
                }

                DB::table('budget_category')
                    ->insertOrIgnore([
                        'budget_id' => $budgetId,
                        'category_id' => $categoryId,
                    ]);
            }
        }

        /*
         * =========================================================
         * CREDIT CARDS
         * =========================================================
         */

        foreach ($payload['credit_cards'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            /*
             * Abbuchungskonto ist optional (Karten ohne Konto brachen
             * die Wiederherstellung früher ab).
             */
            $accountId = null;

            if ($isFilled($item['account_id'] ?? null)) {
                $accountId = $accountMap[$item['account_id']] ?? null;

                if (!$accountId) {
                    throw new \RuntimeException(
                        'Eine Kreditkarte verweist auf ein unbekanntes Konto.'
                    );
                }
            }

            $cardAccountId = $isFilled($item['card_account_id'] ?? null)
                ? ($accountMap[$item['card_account_id']] ?? null)
                : null;

            $query = DB::table('credit_cards')
                ->where('user_id', $user->id)
                ->where('name', $item['name'] ?? '');

            $accountId === null
                ? $query->whereNull('account_id')
                : $query->where('account_id', $accountId);

            if ($isFilled($item['last_four'] ?? null)) {
                $query->where('last_four', $item['last_four']);
            } else {
                $query->whereNull('last_four');
            }

            $existing = $query->first();

            if ($existing) {
                $creditCardId = $existing->id;

                if ($cardAccountId !== null && $existing->card_account_id === null) {
                    DB::table('credit_cards')->where('id', $existing->id)->update(['card_account_id' => $cardAccountId]);
                }
            } else {
                $creditCardId = DB::table('credit_cards')
                    ->insertGetId([
                        'user_id' => $user->id,
                        'account_id' => $accountId,
                        'card_account_id' => $cardAccountId,
                        'name' =>
                            $item['name'] ?? 'Kreditkarte',
                        'issuer' => $item['issuer'] ?? null,
                        'provider_id' => $providerExists(
                            $item['provider_id'] ?? null
                        ),
                        'last_four' =>
                            $item['last_four'] ?? null,
                        'credit_limit' =>
                            $item['credit_limit'] ?? null,
                        'current_balance' =>
                            $item['current_balance'] ?? 0,
                        'billing_day' =>
                            $item['billing_day'] ?? null,
                        'payment_due_day' =>
                            $item['payment_due_day'] ?? null,
                        'color' => $item['color'] ?? null,
                        'is_active' =>
                            $item['is_active'] ?? true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                $result['credit_cards']++;
            }

            $creditCardMap[$item['id']] = $creditCardId;

            /*
             * Statements immer verarbeiten.
             */
            foreach (($item['statements'] ?? []) as $statement) {
                if (!is_array($statement)) {
                    continue;
                }

                if (
                    !isset($statement['period_start']) ||
                    !isset($statement['period_end'])
                ) {
                    throw new \RuntimeException(
                        'Ein Kreditkarten-Statement enthält keinen gültigen Zeitraum.'
                    );
                }

                $inserted = DB::table('credit_card_statements')
                    ->insertOrIgnore([
                        'credit_card_id' => $creditCardId,
                        'period_start' =>
                            $statement['period_start'],
                        'period_end' =>
                            $statement['period_end'],
                        'due_date' =>
                            $statement['due_date'] ?? null,
                        'amount' =>
                            $statement['amount'] ?? 0,
                        'status' =>
                            $statement['status'] ?? 'open',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($inserted) {
                    $result['credit_card_statements']++;
                }
            }
        }

        /*
         * =========================================================
         * TRANSACTION CREDIT CARDS
         * =========================================================
         *
         * Kreditkarten werden erst nach den Transaktionen
         * wiederhergestellt. Daher wird credit_card_id für neu
         * angelegte Transaktionen hier nachgetragen.
         */

        foreach ($payload['transactions'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            $transactionId =
                $newTransactionIds[$item['id']] ?? null;

            if (!$transactionId) {
                continue;
            }

            if (!$isFilled($item['credit_card_id'] ?? null)) {
                continue;
            }

            $creditCardId =
                $creditCardMap[$item['credit_card_id']] ?? null;

            if (!$creditCardId) {
                continue;
            }

            DB::table('transactions')
                ->where('id', $transactionId)
                ->update([
                    'credit_card_id' => $creditCardId,
                ]);
        }

        /*
         * =========================================================
         * LOANS
         * =========================================================
         */

        foreach ($payload['loans'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }

            /*
             * account_id darf bei Krediten NULL sein.
             * Wenn eine konkrete Account-ID vorhanden ist,
             * muss sie aber zwingend im Backup vorhanden sein
             * und auf ein lokales Konto gemappt werden können.
             */
            $accountId = null;

            if ($isFilled($item['account_id'] ?? null)) {
                $backupAccountId = $item['account_id'];

                $accountId =
                    $accountMap[$backupAccountId] ?? null;

                if (!$accountId) {
                    throw new \RuntimeException(
                        'Ein Kredit verweist auf ein unbekanntes Konto.'
                    );
                }
            }

            $existing = DB::table('loans')
                ->where('user_id', $user->id)
                ->where('account_id', $accountId)
                ->where('name', $item['name'] ?? '')
                ->where(
                    'start_date',
                    $item['start_date'] ?? null
                )
                ->where(
                    'principal_amount',
                    $item['principal_amount'] ?? 0
                )
                ->first();

            if ($existing) {
                $loanId = $existing->id;
            } else {
                $loanId = DB::table('loans')->insertGetId([
                    'user_id' => $user->id,
                    'account_id' => $accountId,
                    'name' => $item['name'] ?? 'Kredit',
                    'creditor_name' =>
                        $item['creditor_name'] ?? null,
                    'provider_id' => $providerExists(
                        $item['provider_id'] ?? null
                    ),
                    'creditor_icon' =>
                        $item['creditor_icon'] ?? null,
                    'creditor_color' =>
                        $item['creditor_color'] ?? null,
                    'principal_amount' =>
                        $item['principal_amount'] ?? 0,
                    'paid_amount' =>
                        $item['paid_amount'] ?? 0,
                    'interest_rate' =>
                        $item['interest_rate'] ?? 0,
                    'effective_rate' =>
                        $item['effective_rate'] ?? null,
                    'installment_amount' =>
                        $item['installment_amount'] ?? 0,
                    'contract_total' =>
                        $item['contract_total'] ?? null,
                    'financed_costs' =>
                        $item['financed_costs'] ?? null,
                    'total_installments' =>
                        $item['total_installments'] ?? 0,
                    'paid_installments' =>
                        $item['paid_installments'] ?? 0,
                    'start_date' =>
                        $item['start_date'] ?? null,
                    'end_date' =>
                        $item['end_date'] ?? null,
                    'type' => $item['type'] ?? null,
                    'is_active' =>
                        $item['is_active'] ?? true,
                    'notes' =>
                        $item['notes'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $result['loans']++;
            }

            $loanMap[$item['id']] = $loanId;

            /*
             * Zahlungen immer verarbeiten,
             * auch bei bereits vorhandenem Kredit.
             */
            foreach (($item['payments'] ?? []) as $payment) {
                if (!is_array($payment)) {
                    continue;
                }

                if (
                    !isset($payment['installment_number']) ||
                    !isset($payment['due_date'])
                ) {
                    throw new \RuntimeException(
                        'Eine Kreditzahlung enthält keine gültige Rateninformation.'
                    );
                }

                $transactionId =
                    $transactionMap[
                        $payment['transaction_id'] ?? 0
                    ] ?? null;

                $inserted = DB::table('loan_payments')
                    ->insertOrIgnore([
                        'loan_id' => $loanId,
                        'transaction_id' => $transactionId,
                        'installment_number' =>
                            $payment['installment_number'],
                        'due_date' =>
                            $payment['due_date'],
                        'amount' =>
                            $payment['amount'] ?? 0,
                        'interest_amount' =>
                            $payment['interest_amount'] ?? 0,
                        'principal_amount' =>
                            $payment['principal_amount'] ?? 0,
                        'remaining_amount' =>
                            $payment['remaining_amount'] ?? 0,
                        'payment_type' =>
                            $payment['payment_type'] ?? 'regular',
                        'paid_date' =>
                            $payment['paid_date'] ?? null,
                        'status' =>
                            $payment['status'] ?? 'planned',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($inserted) {
                    $result['loan_payments']++;
                }
            }
        }

        /*
         * =========================================================
         * DASHBOARD SETTINGS
         * =========================================================
         */

        if (
            !empty($payload['dashboard_settings']) &&
            is_array($payload['dashboard_settings'])
        ) {
            $settings = $payload['dashboard_settings'];

            $existing = DB::table('dashboard_settings')
                ->where('user_id', $user->id)
                ->exists();

            $values = [
                'widgets' => json_encode(
                    $settings['widgets'] ?? []
                ),
                'widget_order' => json_encode(
                    $settings['widget_order'] ?? []
                ),
                'display_mode' =>
                    $settings['display_mode'] ?? 'standard',
                'updated_at' => now(),
            ];

            if (!$existing) {
                $values['created_at'] = now();
            }

            DB::table('dashboard_settings')
                ->updateOrInsert(
                    ['user_id' => $user->id],
                    $values
                );
        }

        /*
         * =========================================================
         * EINSTELLUNGEN
         * =========================================================
         */

        if (!empty($payload['settings']) && is_array($payload['settings'])) {
            $source = $payload['settings'];

            $values = array_filter([
                'currency' => is_string($source['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $source['currency']) ? $source['currency'] : null,
                'decimal_places' => in_array($source['decimal_places'] ?? null, [0, 2], true) ? $source['decimal_places'] : null,
                'date_format' => in_array($source['date_format'] ?? null, ['d.m.Y', 'Y-m-d', 'd/m/Y', 'm/d/Y'], true) ? $source['date_format'] : null,
                'first_day_of_week' => in_array($source['first_day_of_week'] ?? null, [1, 6, 7], true) ? $source['first_day_of_week'] : null,
                'month_start_day' => is_int($source['month_start_day'] ?? null) && $source['month_start_day'] >= 1 && $source['month_start_day'] <= 28 ? $source['month_start_day'] : null,
                'default_account_id' => $accountMap[$source['default_account_id'] ?? 0] ?? null,
                'default_category_id' => $categoryMap[$source['default_category_id'] ?? 0] ?? null,
            ], fn ($value) => $value !== null);

            if ($values !== []) {
                $exists = DB::table('settings')->where('user_id', $user->id)->exists();

                DB::table('settings')->updateOrInsert(
                    ['user_id' => $user->id],
                    $values + ['updated_at' => now()] + ($exists ? [] : ['created_at' => now()])
                );
            }
        }


        /*
         * =========================================================
         * MONATSPLAN
         * =========================================================
         *
         * Vorhandene Monate, Gruppen (gleicher Name) und Posten
         * (gleicher Name, Betrag, Rhythmus und Beginn) werden ergänzt,
         * nicht dupliziert.
         */

        foreach ($payload['plan_months'] ?? [] as $monthItem) {
            if (!is_array($monthItem) || !$isFilled($monthItem['month'] ?? null)) {
                continue;
            }

            try {
                $monthStart = \Carbon\Carbon::parse($monthItem['month'])->startOfMonth();
            } catch (\Throwable) {
                continue;
            }

            $planMonth = PlanMonth::query()
                ->where('user_id', $user->id)
                ->whereDate('month', $monthStart->toDateString())
                ->first();

            if (!$planMonth) {
                $planMonth = PlanMonth::create(['user_id' => $user->id, 'month' => $monthStart->toDateString()]);
                $result['plan_months']++;

                if (is_numeric($monthItem['start_balance'] ?? null)) {
                    $planMonth->update(['start_balance' => round((float) $monthItem['start_balance'], 2)]);
                }
            }

            foreach ((array) ($monthItem['groups'] ?? []) as $groupItem) {
                if (!is_array($groupItem) || !$isFilled($groupItem['name'] ?? null)) {
                    continue;
                }

                $groupName = Str::limit(trim((string) $groupItem['name']), 255, '');

                $group = $planMonth->groups()->get()
                    ->first(fn (PlanGroup $existingGroup) => mb_strtolower($existingGroup->name) === mb_strtolower($groupName));

                $group ??= $planMonth->groups()->create([
                    'name' => $groupName,
                    'kind' => array_key_exists($groupItem['kind'] ?? '', PlanGroup::KINDS) ? $groupItem['kind'] : PlanGroup::KIND_EXPENSE,
                    'icon' => filled($groupItem['icon'] ?? null) ? Str::limit((string) $groupItem['icon'], 60, '') : null,
                    'color' => is_string($groupItem['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $groupItem['color']) ? $groupItem['color'] : null,
                    'sort_order' => (int) ($groupItem['sort_order'] ?? 0),
                ]);

                $existingItems = $group->items()->get();

                foreach ((array) ($groupItem['items'] ?? []) as $planItem) {
                    if (!is_array($planItem) || !$isFilled($planItem['name'] ?? null)) {
                        continue;
                    }

                    $name = Str::limit(trim((string) $planItem['name']), 255, '');
                    $amount = round((float) ($planItem['amount'] ?? 0), 2);
                    $interval = array_key_exists($planItem['interval'] ?? '', \App\Models\PlanItem::INTERVALS) ? $planItem['interval'] : \App\Models\PlanItem::MONTHLY;
                    $startsOn = $isFilled($planItem['starts_on'] ?? null) ? substr((string) $planItem['starts_on'], 0, 10) : null;
                    $endsOn = $isFilled($planItem['ends_on'] ?? null) ? substr((string) $planItem['ends_on'], 0, 10) : null;

                    $duplicate = $existingItems->first(fn ($existingItem) => mb_strtolower($existingItem->name) === mb_strtolower($name)
                        && round((float) $existingItem->amount, 2) === $amount
                        && $existingItem->interval === $interval
                        && $existingItem->starts_on?->toDateString() === $startsOn);

                    if ($duplicate) {
                        continue;
                    }

                    $created = $group->items()->create([
                        'name' => $name,
                        'amount' => $amount,
                        'note' => $isFilled($planItem['note'] ?? null) ? Str::limit((string) $planItem['note'], 255, '') : null,
                        'interval' => $interval,
                        'due_day' => isset($planItem['due_day']) && (int) $planItem['due_day'] >= 1 && (int) $planItem['due_day'] <= 31 ? (int) $planItem['due_day'] : null,
                        'starts_on' => $startsOn,
                        'ends_on' => $endsOn,
                        'sort_order' => (int) ($planItem['sort_order'] ?? 0),
                    ]);

                    $existingItems->push($created);
                    $result['plan_items']++;
                }
            }
        }

        // Ältere Backups ohne Empfänger: Händlernamen den Empfängern zuordnen.
        app(\App\Services\PayeeService::class)->assignUnassigned($user->id);

        return $result;
    }

}
