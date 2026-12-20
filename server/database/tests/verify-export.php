<?php
declare(strict_types=1);

/**
 * Vérification HORS LIGNE des chaînes signées exportées par export-chaines.sh (lot 0.2-6, test de restauration de la base).
 *
 *   php verify-export.php DOSSIER                 vérifie une copie (registre des joueurs, des guildes, journal d'audit du HQ)
 *   php verify-export.php DOSSIER DOSSIER_PROD    et compare : chaque chaîne de la copie doit être le DÉBUT exact de celle de la
 *                                                 production (les trois chaînes sont en ajout seul : une copie plus ancienne est
 *                                                 un préfixe, jamais autre chose)
 *
 * À lancer en root sur web-vm-01 : les clés sont lues dans config/game/.env (LEDGER_KEY) et config/hq/.env (HQ_AUDIT_KEY).
 * AUCUNE connexion à la base : seules les fonctions de signature du code déployé sont utilisées (Ledger::seal, GuildLedger::seal,
 * Audit::seal et Audit::normalize, par réflexion), donc la formule n'est jamais recopiée ici. Les contrôles sont ceux de
 * Ledger::verify, GuildLedger::verify et Audit::verify (numéros sans trou, empreinte précédente, solde, signature, tête de chaîne).
 * Sortie : lignes « OK » / « ECHEC » / « INFO », puis « === Resultat : N OK, M ECHEC ». Code 0 si tout est conforme, 1 sinon,
 * 2 si le code ou les clés ne se chargent pas (arrêt net).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', getenv('VOID_ROOT') ?: '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', 'cli');
define('LOG_CHANNEL', 'cli');
require BASE_PATH . '/app/bootstrap.php';

$stop = static function (string $msg): never {
    fwrite(STDERR, "ARRET : $msg\n");
    exit(2);
};
foreach ([App\Game\Ledger::class, App\Game\GuildLedger::class, Hq\Security\Audit::class] as $cls) {
    if (!class_exists($cls)) {
        $stop("$cls ne se charge pas");
    }
}
// Les deux fichiers de configuration : LEDGER_KEY (jeu) puis HQ_AUDIT_KEY (HQ). Aucune clé n'est affichée.
foreach (['game', 'hq'] as $p) {
    $f = BASE_PATH . "/config/$p/.env";
    if (!is_readable($f)) {
        $stop("$f illisible (a lancer en root)");
    }
    App\Core\Config::load($f);
}
foreach (['LEDGER_KEY', 'HQ_AUDIT_KEY'] as $k) {
    if (preg_match('/^[a-f0-9]{64}$/', (string) cfg($k, '')) !== 1) {
        $stop("$k absente ou invalide");
    }
}

$dir = rtrim((string) ($argv[1] ?? ''), '/');
$prodDir = isset($argv[2]) ? rtrim((string) $argv[2], '/') : null;
if ($dir === '' || !is_dir($dir)) {
    $stop('usage : php verify-export.php DOSSIER [DOSSIER_PROD]');
}
if ($prodDir !== null && !is_dir($prodDir)) {
    $stop("dossier de production introuvable : $prodDir");
}

$fn = static function (string $class, string $method): Closure {
    $m = new ReflectionMethod($class, $method);
    return $m->getClosure(null);
};
try {
    $ledgerSeal = $fn(App\Game\Ledger::class, 'seal');
    $guildSeal = $fn(App\Game\GuildLedger::class, 'seal');
    $auditSeal = $fn(Hq\Security\Audit::class, 'seal');
    $auditNorm = $fn(Hq\Security\Audit::class, 'normalize');
} catch (ReflectionException $ex) {
    $stop('fonction de signature introuvable : ' . $ex->getMessage());
}

const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
$ok = 0;
$ko = 0;
$line = static function (bool $good, string $label, string $detail = '') use (&$ok, &$ko): void {
    if ($good) {
        $ok++;
        echo "OK     $label\n";
    } else {
        $ko++;
        echo "ECHEC  $label" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
};
$info = static function (string $msg): void {
    echo "INFO   $msg\n";
};

/** @return list<array<string,mixed>>|null null si le fichier n'existe pas */
$read = static function (string $d, string $name) use ($stop): ?array {
    $f = "$d/$name";
    if (!is_file($f)) {
        return null;
    }
    $rows = [];
    $h = fopen($f, 'rb');
    $n = 0;
    while (($l = fgets($h)) !== false) {
        $n++;
        $l = rtrim($l, "\r\n");
        if ($l === '') {
            continue;
        }
        try {
            $r = json_decode($l, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $stop("$f ligne $n : JSON illisible (export abime ?)");
        }
        if (!is_array($r)) {
            $stop("$f ligne $n : objet attendu");
        }
        $rows[] = $r;
    }
    fclose($h);
    return $rows;
};

/** Empreintes du fichier SHA256SUMS de l'export : l'export n'a pas été modifié depuis sa création. */
$sums = static function (string $d): array {
    $f = "$d/SHA256SUMS";
    if (!is_file($f)) {
        return [false, 'SHA256SUMS absent'];
    }
    $bad = [];
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/', $l, $m) !== 1) {
            return [false, 'SHA256SUMS illisible'];
        }
        $p = $d . '/' . preg_replace('#^\./#', '', $m[2]);
        if (!is_file($p) || hash_file('sha256', $p) !== $m[1]) {
            $bad[] = basename($p);
        }
    }
    return [$bad === [], $bad === [] ? '' : 'differents : ' . implode(', ', $bad)];
};

$s = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
$i = static fn (mixed $v): ?int => $v === null ? null : (int) $v;

/**
 * Rejoue une chaîne. $sealRow calcule la signature attendue d'une ligne ; $head = [metal|null, seq, last_hash] ou null si absente.
 * @return array{errors:list<string>, seq:int, balance:int, hashes:array<int,string>}
 */
$replay = static function (array $rows, ?array $head, callable $sealRow, bool $withBalance): array {
    $errors = [];
    $prev = GENESIS;
    $balance = 0;
    $seq = 0;
    $hashes = [];
    foreach ($rows as $e) {
        $seq++;
        if ((int) $e['seq'] !== $seq) {
            $errors[] = 'seq_gap@' . $e['seq'];
            $seq = (int) $e['seq'];
        }
        if ((string) $e['prev_hash'] !== $prev) {
            $errors[] = 'prev_hash@' . $e['seq'];
        }
        if ($withBalance) {
            $balance += (int) $e['delta'];
            if ($balance !== (int) $e['balance_after']) {
                $errors[] = 'balance@' . $e['seq'];
                $balance = (int) $e['balance_after'];
            }
        }
        if (!hash_equals($sealRow($e), (string) $e['entry_hash'])) {
            $errors[] = 'hmac@' . $e['seq'];
        }
        $prev = (string) $e['entry_hash'];
        $hashes[(int) $e['seq']] = $prev;
    }
    if ($head === null) {
        if ($rows !== []) {
            $errors[] = 'head_missing';
        }
    } else {
        if ($withBalance && (int) $head[0] !== $balance) {
            $errors[] = 'wallet_balance';
        }
        if ((int) $head[1] !== $seq) {
            $errors[] = 'head_seq';
        }
        if ((string) $head[2] !== $prev) {
            $errors[] = 'head_hash';
        }
    }
    return ['errors' => $errors, 'seq' => $seq, 'balance' => $balance, 'hashes' => $hashes];
};

/** Regroupe des lignes par clé (déjà triées par l'export). */
$group = static function (array $rows, string $key): array {
    $g = [];
    foreach ($rows as $r) {
        $g[(int) $r[$key]][] = $r;
    }
    return $g;
};

/**
 * Vérifie un export complet. @return array{ledger:array<int,array>, guild:array<int,array>, audit:?array, users:array<int,array>, guilds:array<int,array>}
 */
$check = static function (string $d, string $label) use ($read, $replay, $group, $line, $info, $s, $i, $ledgerSeal, $guildSeal, $auditSeal, $auditNorm, $sums): array {
    echo "--- $label : $d\n";
    if (is_file("$d/meta.txt")) {
        foreach (file("$d/meta.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $m) {
            $info($m);
        }
    }
    [$good, $why] = $sums($d);
    $line($good, "$label : fichiers de l'export intacts (SHA256SUMS)", $why);

    $users = [];
    foreach ($read($d, 'users.jsonl') ?? [] as $u) {
        $users[(int) $u['id']] = $u;
    }
    // Registre des joueurs
    $entries = $read($d, 'ledger.jsonl');
    $wallets = $read($d, 'wallets.jsonl');
    $line($entries !== null && $wallets !== null, "$label : registre des joueurs present dans l'export");
    $heads = [];
    foreach ($wallets ?? [] as $w) {
        $heads[(int) $w['user_id']] = [(int) $w['metal'], (int) $w['seq'], (string) $w['last_hash']];
    }
    $byUser = $group($entries ?? [], 'user_id');
    $ledger = [];
    $bad = [];
    $total = 0;
    foreach (array_unique(array_merge(array_keys($byUser), array_keys($heads))) as $uid) {
        $r = $replay($byUser[$uid] ?? [], $heads[$uid] ?? null, static fn (array $e): string => $ledgerSeal(
            (string) $e['prev_hash'], (int) $e['user_id'], (int) $e['seq'], (int) $e['delta'], (int) $e['balance_after'],
            (string) $e['reason'], $s($e['ref_type']), $s($e['ref_id']), (string) $e['idem_key'], (string) $e['actor'],
            $i($e['actor_id']), (string) $e['created_at']
        ), true);
        $ledger[$uid] = $r;
        $total += $r['balance'];
        if ($r['errors'] !== []) {
            $bad[] = "joueur $uid : " . implode(',', array_slice($r['errors'], 0, 5));
        }
    }
    $line($bad === [], sprintf('%s : registre des joueurs : %d chaine(s), %d ecriture(s), %d metal au total, signatures et soldes conformes',
        $label, count($ledger), count($entries ?? []), $total), implode(' ; ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? ' ...' : ''));
    $neg = 0;
    foreach ($entries ?? [] as $e) {
        $neg += (int) $e['balance_after'] < 0 ? 1 : 0;
    }
    $line($neg === 0, "$label : aucun solde negatif dans le registre", "$neg ecriture(s)");

    // Registre des guildes (absent d'une sauvegarde antérieure à la migration 018)
    $guild = [];
    $guilds = [];
    $gentries = $read($d, 'guild_ledger.jsonl');
    if ($gentries === null) {
        $info("$label : pas de registre des guildes dans l'export (base anterieure a la migration 018)");
    } else {
        foreach ($read($d, 'guilds.jsonl') ?? [] as $g) {
            $guilds[(int) $g['id']] = $g;
        }
        $gheads = [];
        foreach ($read($d, 'guild_wallets.jsonl') ?? [] as $w) {
            $gheads[(int) $w['guild_id']] = [(int) $w['metal'], (int) $w['seq'], (string) $w['last_hash']];
        }
        $byGuild = $group($gentries, 'guild_id');
        $bad = [];
        foreach (array_unique(array_merge(array_keys($byGuild), array_keys($gheads))) as $gid) {
            $r = $replay($byGuild[$gid] ?? [], $gheads[$gid] ?? null, static fn (array $e): string => $guildSeal(
                (string) $e['prev_hash'], (int) $e['guild_id'], (int) $e['seq'], (int) $e['delta'], (int) $e['balance_after'],
                (string) $e['reason'], (string) $e['idem_key'], $i($e['actor_id']), (string) $e['created_at']
            ), true);
            $guild[$gid] = $r;
            if ($r['errors'] !== []) {
                $bad[] = "guilde $gid : " . implode(',', array_slice($r['errors'], 0, 5));
            }
        }
        $line($bad === [], sprintf('%s : registre des guildes : %d chaine(s), %d ecriture(s), conformes', $label, count($guild), count($gentries)),
            implode(' ; ', array_slice($bad, 0, 5)));
    }

    // Journal d'audit du HQ
    $audit = null;
    $arows = $read($d, 'audit.jsonl');
    if ($arows === null) {
        $info("$label : pas de journal d'audit du HQ dans l'export");
    } else {
        $ah = null;
        foreach ($read($d, 'audit_head.jsonl') ?? [] as $h) {
            if ((int) $h['id'] === 1) {
                $ah = [null, (int) $h['seq'], (string) $h['last_hash']];
            }
        }
        $badIp = 0;
        $audit = $replay($arows, $ah, static function (array $r) use ($auditSeal, $auditNorm, &$badIp): string {
            $ip = @hex2bin((string) $r['ip_hex']);
            if ($ip === false) {
                $badIp++;
                $ip = '';
            }
            $row = $r;
            $row['ip'] = $ip;
            return $auditSeal((string) $r['prev_hash'], $auditNorm($row));
        }, false);
        $line($audit['errors'] === [] && $badIp === 0,
            sprintf("%s : journal d'audit du HQ : %d entree(s), chaine et signatures conformes", $label, count($arows)),
            implode(',', array_slice($audit['errors'], 0, 8)) . ($badIp > 0 ? " ; $badIp adresse(s) illisible(s)" : ''));
    }
    return ['ledger' => $ledger, 'guild' => $guild, 'audit' => $audit, 'users' => $users, 'guilds' => $guilds];
};

$copy = $check($dir, 'COPIE');

if ($prodDir !== null) {
    $prod = $check($prodDir, 'PRODUCTION');
    echo "--- Comparaison : la copie doit etre le debut exact de la production\n";
    // Joueurs
    $same = 0;
    $gone = ['test' => 0, 'autres' => []];
    $diff = [];
    $grown = 0;
    foreach ($copy['ledger'] as $uid => $c) {
        if (!isset($prod['ledger'][$uid])) {
            if ((int) ($copy['users'][$uid]['test'] ?? 0) === 1) {
                $gone['test']++;
            } else {
                $gone['autres'][] = $uid;
            }
            continue;
        }
        $p = $prod['ledger'][$uid];
        foreach ($c['hashes'] as $seq => $h) {
            if (($p['hashes'][$seq] ?? null) !== $h) {
                $diff[] = "joueur $uid @$seq";
                continue 2;
            }
        }
        $same++;
        $grown += $p['seq'] > $c['seq'] ? 1 : 0;
    }
    $line($diff === [], "registre des joueurs : $same chaine(s) de la copie identiques au debut de la production ($grown ont grandi depuis)",
        implode(', ', array_slice($diff, 0, 8)));
    $line($gone['autres'] === [], 'registre des joueurs : aucun compte reel de la copie absent de la production'
        . ($gone['test'] > 0 ? " ({$gone['test']} compte(s) de test supprime(s) depuis : normal)" : ''),
        'absents : ' . implode(', ', array_slice($gone['autres'], 0, 10)));
    $new = count(array_diff_key($prod['ledger'], $copy['ledger']));
    $info("registre des joueurs : $new chaine(s) de la production n'existaient pas encore dans la copie");
    // Guildes
    if ($copy['guild'] !== []) {
        $same = 0;
        $diff = [];
        $goneTest = 0;
        $goneReal = [];
        foreach ($copy['guild'] as $gid => $c) {
            if (!isset($prod['guild'][$gid])) {
                if ((int) ($copy['guilds'][$gid]['test'] ?? 0) === 1) {
                    $goneTest++;
                } else {
                    $goneReal[] = $gid;
                }
                continue;
            }
            foreach ($c['hashes'] as $seq => $h) {
                if (($prod['guild'][$gid]['hashes'][$seq] ?? null) !== $h) {
                    $diff[] = "guilde $gid @$seq";
                    continue 2;
                }
            }
            $same++;
        }
        $line($diff === [] && $goneReal === [], "registre des guildes : $same chaine(s) identiques au debut de la production"
            . ($goneTest > 0 ? " ($goneTest guilde(s) de test supprimee(s) depuis : normal)" : ''),
            implode(', ', array_slice(array_merge($diff, array_map(static fn ($g) => "guilde $g absente", $goneReal)), 0, 8)));
    }
    // Journal d'audit : une seule chaîne, jamais purgée
    if ($copy['audit'] !== null) {
        if ($prod['audit'] === null) {
            $line(false, "journal d'audit : present dans la copie, absent de l'export de production");
        } else {
            $diff = [];
            foreach ($copy['audit']['hashes'] as $seq => $h) {
                if (($prod['audit']['hashes'][$seq] ?? null) !== $h) {
                    $diff[] = "@$seq";
                    if (count($diff) >= 8) {
                        break;
                    }
                }
            }
            $line($diff === [], sprintf("journal d'audit : les %d entree(s) de la copie sont le debut exact de la production (%d aujourd'hui)",
                $copy['audit']['seq'], $prod['audit']['seq']), implode(',', $diff));
        }
    }
}

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
