<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Logger;
use App\Core\Req;
use App\Game\GameException;
use App\Game\Instability;
use App\Game\InstabilityRules;
use App\Game\LedgerException;
use App\Game\Station;
use App\Security\Auth;
use Throwable;

/**
 * API de l'événement d'instabilité (0.1b-8C). L'identité vient UNIQUEMENT de la session. Le client n'envoie que la VALEUR essayée
 * (entier de 1 à 7) : le serveur décide du coût, de la durée, de la cible cachée (jamais envoyée avant la fin), du résultat et de l'effet.
 * Aucune route ne permet de déclencher ni de résoudre un événement : l'ouverture se fait par le cron (désactivé par défaut) ou par
 * l'outil en ligne de commande, jamais par le HQ ni par le client.
 */
final class EventController
{
    /** GET /api/event : l'événement du joueur (ou null). Règle d'abord la station : un délai dépassé est visible dès cette lecture. */
    public function show(): void
    {
        $this->run(function (int $uid): array {
            Station::run($uid, 'state');
            return ['event' => Instability::view($uid)];
        });
    }

    /** POST /api/event/calibrate  {"value": 1..7} : un essai (5 métal). Réponse : « low », « high » ou « ok », l'événement et la station. */
    public function calibrate(): void
    {
        $this->run(function (int $uid): array {
            $value = Req::input('value');
            if (!InstabilityRules::validValue($value)) {
                throw new GameException('invalid_value');
            }
            $station = Station::run($uid, 'calibrate', $value);
            return ['calibration' => $station['calibration'] ?? null, 'event' => Instability::view($uid), 'station' => self::withoutCalibration($station)];
        });
    }

    /** @param array<string,mixed> $station */
    private static function withoutCalibration(array $station): array
    {
        unset($station['calibration'], $station['already']);
        return $station;
    }

    private function run(callable $fn): void
    {
        $uid = Auth::id();
        if ($uid === null) {
            json_out(['ok' => false, 'error' => 'auth'], 401);
        }
        try {
            json_out(['ok' => true] + $fn($uid));
        } catch (GameException | LedgerException $ex) {
            $status = match ($ex->errorCode) {
                'invalid_value' => 422,
                'no_event', 'event_closed', 'attempts_exhausted', 'insufficient_funds' => 409,
                'no_user' => 403,
                default => 500,
            };
            if ($status === 500) {
                Logger::error('event_error', ['code' => $ex->errorCode, 'user' => $uid]);
                json_out(['ok' => false, 'error' => 'server_error'], 500);
            }
            json_out(['ok' => false, 'error' => $ex->errorCode], $status);
        } catch (Throwable $ex) {
            Logger::error('event_exception', ['user' => $uid, 'type' => $ex::class, 'err' => $ex->getMessage()]);
            json_out(['ok' => false, 'error' => 'server_error'], 500);
        }
    }
}
