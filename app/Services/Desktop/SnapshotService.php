<?php

namespace App\Services\Desktop;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Fournit aux applications desktop les données à copier localement.
 */
class SnapshotService
{
    /** Tables lisibles par tous les rôles. */
    private const TABLES = [
        'users', 'clients', 'suppliers', 'epaisseurs', 'contrats', 'planche_couleurs',
        'planches', 'planche_details', 'planche_bons_livraison', 'planche_bon_livraison_lignes',
    ];

    /** Tables financières : jamais envoyées à un comptable. */
    private const ADMIN_TABLES = [
        'planche_tarifs', 'transactions', 'payments', 'caisses', 'caisse_transactions',
        'caisse_transfers', 'caisse_closures', 'historique_client_soldes',
        'accounting_histories', 'planche_benefit_histories',
    ];

    /** Colonnes sensibles masquées pour les comptables. */
    private const ADMIN_COLUMNS = [
        'planche_bon_livraison_lignes' => ['prix_de_revient'],
    ];

    private const ONLY_COLUMNS = [
        'users' => ['id', 'name', 'email', 'role', 'created_at', 'updated_at'],
    ];

    /**
     * @param  string|null  $since  Valeur `pulled_at` du précédent appel ; null = copie complète.
     */
    public function pull(User $user, ?string $since = null): array
    {
        $isAdmin = $user->role === 'admin';
        $tables  = $this->tablesFor($user);

        return DB::transaction(function () use ($user, $since, $isAdmin, $tables) {
            // Marge de recouvrement : une écriture validée juste après la lecture n'est pas perdue
            $pulledAt = now()->subSeconds(10)->format('Y-m-d H:i:s');
            $data     = [];
            $checks   = [];

            foreach ($tables as $table) {
                $rows = DB::table($table)
                    ->when($since, fn ($q) => $q->where('updated_at', '>=', $since))
                    ->orderBy('id')
                    ->get(self::ONLY_COLUMNS[$table] ?? ['*']);

                if (! $isAdmin) {
                    foreach (self::ADMIN_COLUMNS[$table] ?? [] as $column) {
                        $rows->each(fn ($row) => $row->{$column} = null);
                    }
                }

                $data[$table] = $rows;

                // Permet à l'application de détecter les suppressions définitives
                $check          = DB::table($table)->selectRaw('COUNT(*) as c, COALESCE(SUM(id), 0) as s')->first();
                $checks[$table] = [(int) $check->c, (int) $check->s];
            }

            return [
                'full'      => $since === null,
                'pulled_at' => $pulledAt,
                'user'      => $user->only(['id', 'name', 'email', 'role']),
                'data'      => $data,
                'checks'    => $checks,
            ];
        });
    }

    /**
     * Identifiants existants, pour retirer localement les lignes supprimées du serveur.
     *
     * @param  array<int, string>  $tables
     */
    public function ids(User $user, array $tables): array
    {
        return collect($tables)
            ->intersect($this->tablesFor($user))
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->pluck('id')])
            ->all();
    }

    private function tablesFor(User $user): array
    {
        return $user->role === 'admin' ? [...self::TABLES, ...self::ADMIN_TABLES] : self::TABLES;
    }
}
