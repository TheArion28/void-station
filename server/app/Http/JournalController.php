<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Logger;
use App\Core\Req;
use App\Game\GameException;
use App\Game\Inbox;
use App\Game\LedgerException;
use App\Game\ReturnReport;
use App\Security\Auth;
use Throwable;

/**
 * API du journal du joueur (0.1b-8B) : notifications internes et rapport de retour.
 * L'identité vient UNIQUEMENT de la session. Le client n'envoie que des identifiants de notification, un réglage booléen,
 * ou une borne que le serveur lui a donnée (acquittement du rapport, max_id de la boîte) ; il n'envoie jamais un texte, une durée, un montant ni un solde.
 */
final class JournalController
{
    public function inbox(): void
    {
        $this->run(fn (int $uid): array => Inbox::list($uid));
    }

    /**
     * Corps : {"ids":[1,2,3]} (50 au plus, ses propres notifications seulement) OU {"upto":N}, la borne max_id que le serveur
     * a donnée avec la liste (tout marquer lu jusque-là, jamais au-delà). Les deux formes ensemble, ou aucune : refusé.
     */
    public function read(): void
    {
        $this->run(function (int $uid): array {
            $upto = Req::input('upto');
            $ids = Req::input('ids');
            if ($upto !== null && $ids === null) {
                if (!is_int($upto)) {
                    throw new GameException('invalid_value');
                }
                $n = Inbox::markAllRead($uid, $upto);
            } elseif ($upto === null && is_array($ids)) {
                $n = Inbox::markRead($uid, $ids);
            } else {
                throw new GameException('invalid_value');
            }
            return ['marked' => $n] + Inbox::list($uid);
        });
    }

    /** Corps : {"mute_info":true|false}. */
    public function prefs(): void
    {
        $this->run(function (int $uid): array {
            $mute = Req::input('mute_info');
            if (!is_bool($mute)) {
                throw new GameException('invalid_value');
            }
            Inbox::setMute($uid, $mute);
            return Inbox::list($uid);
        });
    }

    public function report(): void
    {
        $this->run(fn (int $uid): array => ReturnReport::build($uid));
    }

    /** Corps : {"until":<la borne renvoyée par GET /api/report>}. */
    public function ack(): void
    {
        $this->run(fn (int $uid): array => ['acked' => ReturnReport::ack($uid, Req::input('until'))]);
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
                'no_user' => 403,
                default => 500,
            };
            if ($status === 500) {
                Logger::error('journal_error', ['code' => $ex->errorCode, 'user' => $uid]);
                json_out(['ok' => false, 'error' => 'server_error'], 500);
            }
            json_out(['ok' => false, 'error' => $ex->errorCode], $status);
        } catch (Throwable $ex) {
            Logger::error('journal_exception', ['user' => $uid, 'type' => $ex::class, 'err' => $ex->getMessage()]);
            json_out(['ok' => false, 'error' => 'server_error'], 500);
        }
    }
}
