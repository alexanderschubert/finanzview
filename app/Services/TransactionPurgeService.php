<?php

namespace App\Services;

use App\Models\Account;
use App\Models\CreditCard;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;

/**
 * Alle Buchungen eines Kontos oder einer Kreditkarte endgültig löschen.
 *
 * Endgültig heißt: auch bereits gelöschte Buchungen verschwinden. Der Import
 * merkt sich gelöschte Umsätze (damit sie nicht wiederkehren), deshalb könnte
 * man sie sonst nicht neu importieren.
 *
 * Nicht berührt werden Buchungen anderer Konten, auch wenn sie auf dieses Konto
 * umbuchen (zum Beispiel die Kartenzahlung vom Girokonto). Kontostand,
 * Startsaldo und der Ratenplan der Kredite bleiben unverändert.
 */
class TransactionPurgeService
{
    public function accountQuery(Account $account): Builder
    {
        return Transaction::withTrashed()
            ->where('user_id', $account->user_id)
            ->where('account_id', $account->id);
    }

    public function cardQuery(CreditCard $card): Builder
    {
        return Transaction::withTrashed()
            ->where('user_id', $card->user_id)
            ->where(function (Builder $query) use ($card) {
                $query->where('credit_card_id', $card->id);

                if ($card->card_account_id) {
                    $query->orWhere('account_id', $card->card_account_id);
                }
            });
    }

    public function countForAccount(Account $account): int
    {
        return $this->accountQuery($account)->count();
    }

    public function countForCard(CreditCard $card): int
    {
        return $this->cardQuery($card)->count();
    }

    public function purgeAccount(Account $account): int
    {
        return $this->accountQuery($account)->forceDelete();
    }

    public function purgeCard(CreditCard $card): int
    {
        return $this->cardQuery($card)->forceDelete();
    }

    /**
     * Bestätigung: der Name muss getippt werden (Groß- und Kleinschreibung egal).
     */
    public static function confirmed(?string $typed, string $name): bool
    {
        return mb_strtolower(trim((string) $typed)) === mb_strtolower(trim($name)) && trim($name) !== '';
    }
}
