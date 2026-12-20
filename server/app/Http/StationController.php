<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Logger;
use App\Game\GameException;
use App\Game\LedgerException;
use App\Game\Station;
use App\Security\Auth;
use Throwable;

/** API de la station. L'identité vient UNIQUEMENT de la session (G8) ; aucune valeur de jeu n'est lue dans la requête (G2). */
final class StationController
{
    public function show(): void { $this->respond('state'); }

    public function repair(): void { $this->respond('repair'); }

    public function extract(): void { $this->respond('extract'); }

    /** 0.2-7 : agrandir le stock. Aucun corps lu : le niveau visé, le coût et la durée sont décidés par le serveur. */
    public function storage(): void { $this->respond('storage_upgrade'); }

    private function respond(string $action): void
    {
        $uid = Auth::id();
        if ($uid === null) {
            json_out(['ok' => false, 'error' => 'auth'], 401);
        }
        try {
            json_out(['ok' => true] + Station::run($uid, $action));
        } catch (LedgerException | GameException $ex) {
            $status = match ($ex->errorCode) {
                'insufficient_funds', 'relay_not_ready', 'fault_active', 'storage_max' => 409,
                'no_user' => 403,
                default => 500,
            };
            if ($status === 500) {
                Logger::error('station_error', ['code' => $ex->errorCode, 'user' => $uid]);
                json_out(['ok' => false, 'error' => 'server_error'], 500);
            }
            json_out(['ok' => false, 'error' => $ex->errorCode], $status);
        } catch (Throwable $ex) {
            Logger::error('station_exception', ['user' => $uid, 'type' => $ex::class, 'err' => $ex->getMessage()]);
            json_out(['ok' => false, 'error' => 'server_error'], 500);
        }
    }
}
