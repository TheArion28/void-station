<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Logger;
use App\Core\Req;
use App\Game\GameException;
use App\Game\Guild;
use App\Game\GuildEvents;
use App\Game\LedgerException;
use App\Game\Station;
use App\Security\Auth;
use Throwable;

/**
 * API des guildes (lot 0.2-1). L'identité vient UNIQUEMENT de la session. Le client envoie un nom et un mode (création), un pseudo
 * (invitation), ou des identifiants entiers ; jamais un coût, une limite ni un rôle qu'il s'attribuerait. Chaque action renvoie
 * la vue complète de la guilde du joueur : le front n'invente aucun état.
 */
final class GuildController
{
    /** GET /api/guild */
    public function show(): void
    {
        $this->run(fn (int $uid): array => Guild::view($uid));
    }

    /** GET /api/guilds?q=debut */
    public function search(): void
    {
        $this->run(function (int $uid): array {
            $q = Req::get('q', '');
            return Guild::search(is_string($q) ? mb_substr($q, 0, 24) : '');
        });
    }

    /** POST /api/guild/create {"name": "...", "mode": "open|invite|request"} : coût débité par le serveur (registre signé). */
    public function create(): void
    {
        $this->run(function (int $uid): array {
            $station = Station::run($uid, 'guild_create', ['name' => Req::input('name'), 'mode' => Req::input('mode')]);
            unset($station['guild_created'], $station['already']);
            return Guild::view($uid) + ['station' => $station];
        });
    }

    /** POST /api/guild/donate {"amount": entier, "donation_id": "..."} : le serveur décide du plafond, de la capacité et du solde. */
    public function donate(): void
    {
        $this->run(function (int $uid): array {
            $station = Station::run($uid, 'guild_donate', ['amount' => Req::input('amount'), 'id' => Req::input('donation_id')]);
            $donation = $station['donation'] ?? null;
            unset($station['donation'], $station['already']);
            return Guild::view($uid) + ['station' => $station, 'donation' => $donation];
        });
    }

    /** POST /api/guild/event/analyze {} : une analyse par membre et par événement. */
    public function analyze(): void
    {
        $this->run(function (int $uid): array {
            GuildEvents::analyze($uid);
            return Guild::view($uid);
        });
    }

    /** POST /api/guild/event/install {} : fondateur ou officier ; le serveur vérifie analyses, stock et échéance. */
    public function install(): void
    {
        $this->run(function (int $uid): array {
            GuildEvents::install($uid);
            return Guild::view($uid);
        });
    }

    public function join(): void
    {
        $this->run(function (int $uid): array {
            Guild::join($uid, self::id('guild_id'));
            return Guild::view($uid);
        });
    }

    public function request(): void
    {
        $this->run(function (int $uid): array {
            Guild::request($uid, self::id('guild_id'));
            return Guild::view($uid);
        });
    }

    public function invite(): void
    {
        $this->run(function (int $uid): array {
            $name = Req::input('username');
            if (!is_string($name) || $name === '' || mb_strlen($name) > 24) {
                throw new GameException('invalid_value');
            }
            Guild::invite($uid, trim($name));
            return Guild::view($uid);
        });
    }

    public function answer(): void
    {
        $this->run(function (int $uid): array {
            $accept = Req::input('accept');
            if (!is_bool($accept)) {
                throw new GameException('invalid_value');
            }
            Guild::answer($uid, self::id('request_id'), $accept);
            return Guild::view($uid);
        });
    }

    public function cancel(): void
    {
        $this->run(function (int $uid): array {
            Guild::cancel($uid, self::id('request_id'));
            return Guild::view($uid);
        });
    }

    public function leave(): void
    {
        $this->run(function (int $uid): array {
            $d = Guild::leave($uid);
            // 0.2-5 : guilde dissoute par ce départ : ce qui a été versé et perdu (entiers seulement)
            $out = Guild::view($uid) + ['dissolution' => $d === null ? null : ['paid' => $d['paid'], 'lost' => $d['lost']]];
            // 0.2-6 : la part versée change le stock du joueur : la station relue part avec la réponse, comme après une création ou
            // un don (sinon l'écran garde l'ancien solde jusqu'à la lecture suivante)
            if ($d !== null) {
                $out['station'] = Station::run($uid, 'state');
            }
            return $out;
        });
    }

    /** 0.2-5 : emblème collectif. Corps : {symbol, color}, deux entiers du catalogue ; rien d'autre n'est lu. */
    public function emblem(): void
    {
        $this->run(function (int $uid): array {
            Guild::setEmblem($uid, Req::input('symbol'), Req::input('color'));
            return Guild::view($uid);
        });
    }

    public function kick(): void
    {
        $this->run(function (int $uid): array {
            Guild::kick($uid, self::id('user_id'));
            return Guild::view($uid);
        });
    }

    public function role(): void
    {
        $this->run(function (int $uid): array {
            $role = Req::input('role');
            Guild::setRole($uid, self::id('user_id'), is_string($role) ? $role : '');
            return Guild::view($uid);
        });
    }

    public function transfer(): void
    {
        $this->run(function (int $uid): array {
            Guild::transfer($uid, self::id('user_id'));
            return Guild::view($uid);
        });
    }

    public function mode(): void
    {
        $this->run(function (int $uid): array {
            $mode = Req::input('mode');
            Guild::setMode($uid, is_string($mode) ? $mode : '');
            return Guild::view($uid);
        });
    }

    /** Identifiant : un entier JSON strictement positif, rien d'autre (pas de « 3 », pas de 3.0). */
    private static function id(string $key): int
    {
        $v = Req::input($key);
        if (!is_int($v) || $v < 1) {
            throw new GameException('invalid_value');
        }
        return $v;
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
                'invalid_value', 'guild_name_invalid' => 422,
                'forbidden_role' => 403,
                'no_user' => 403,
                'guild_not_found', 'request_not_found' => 404,
                'guild_name_taken', 'already_in_guild', 'not_in_guild', 'guild_full', 'unknown_player', 'player_in_guild',
                'already_invited', 'already_requested', 'too_many_requests', 'too_many_invites', 'request_expired',
                'founder_must_transfer', 'join_closed', 'relay_not_ready', 'insufficient_funds', 'cannot_target_self',
                'target_not_officer', 'not_a_member', 'donation_cap', 'guild_storage_full', 'idempotency_conflict',
                'no_guild_event', 'guild_event_expired', 'already_analyzed', 'analyses_missing', 'guild_metal_missing', 'guild_frozen',
                'guild_dissolving', 'emblem_locked' => 409,
                default => 500,
            };
            if ($status === 500) {
                Logger::error('guild_error', ['code' => $ex->errorCode, 'user' => $uid]);
                json_out(['ok' => false, 'error' => 'server_error'], 500);
            }
            json_out(['ok' => false, 'error' => $ex->errorCode], $status);
        } catch (Throwable $ex) {
            Logger::error('guild_exception', ['user' => $uid, 'type' => $ex::class, 'err' => $ex->getMessage()]);
            json_out(['ok' => false, 'error' => 'server_error'], 500);
        }
    }
}
