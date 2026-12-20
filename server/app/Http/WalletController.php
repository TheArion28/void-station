<?php
declare(strict_types=1);

namespace App\Http;

use App\Game\Ledger;
use App\Security\Auth;

/** Solde du joueur connecté. L'identité vient UNIQUEMENT de la session : aucun identifiant n'est lu dans la requête (G8). */
final class WalletController
{
    public function show(): void
    {
        $uid = Auth::id();
        if ($uid === null) {
            json_out(['ok' => false, 'error' => 'auth'], 401);
        }
        $metal = Ledger::balance($uid);
        if ($metal === null) {
            $metal = Ledger::openAccount($uid);
        }
        json_out(['ok' => true, 'metal' => $metal, 'capacity' => Ledger::capacity($uid)]);
    }
}
