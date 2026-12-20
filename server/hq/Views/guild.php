<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var array $g */
/** @var list<array> $members */
/** @var list<array> $events */
/** @var list<string> $unlocks */
/** @var list<array> $log */
/** @var bool $canModerate */
/** @var bool $canDissolve */
/** @var bool $canApprove */
/** @var array|null $dissolveReq */
/** @var int $shareDays */
/** @var string|null $error */
/** @var string $form */
/** @var string $name */
/** @var string $reason */
$gid = (string) $g['id'];
$open = in_array($g['status'], ['active', 'frozen'], true); // 0.2-5 : rien à modérer pendant une dissolution
$me = (int) ($staff['id'] ?? 0);
?>
<h1>Guilde : <?= e($g['name']) ?></h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<section class="card" aria-labelledby="g1">
  <h2 id="g1">Fiche</h2>
  <dl>
    <dt>État</dt><dd><?= e(Labels::guildStatus((string) $g['status'])) ?></dd>
    <dt>Entrée</dt><dd><?= e(Labels::guildMode((string) $g['join_mode'])) ?></dd>
    <dt>Fondée par</dt><dd><?= e($g['creator']) ?>, le <?= e(substr((string) $g['created_at'], 0, 16)) ?> (UTC), pour <?= e((string) $g['create_cost']) ?> métal</dd>
    <dt>Stock</dt><dd><?= e((string) $g['metal']) ?> métal</dd>
    <dt>Emblème</dt><dd><?= e(Labels::emblem($g['emblem_symbol'], $g['emblem_color'])) ?></dd>
<?php if ($open): ?>
    <dt>Commandant vu</dt><dd><?= e($g['founder_seen'] === null ? 'jamais' : substr((string) $g['founder_seen'], 0, 16) . ' (UTC)') ?></dd>
<?php endif; ?>
    <dt>Débloqué</dt><dd><?= e($unlocks === [] ? '—' : implode(', ', array_map([Labels::class, 'guildUnlock'], $unlocks))) ?></dd>
  </dl>
</section>

<?php if ($canModerate && $open): ?>
<section class="card narrow" aria-labelledby="g2">
  <h2 id="g2">Modération</h2>
  <p class="small">Chaque action demande un motif et la ressaisie de votre mot de passe et d’un code. Elle est inscrite au journal d’audit, et dans l’historique de la guilde sans votre nom.</p>
  <p>
    <a href="/guildes/<?= e($gid) ?>?action=rename">Renommer</a> ·
<?php if ($g['status'] === 'frozen'): ?>
    <a href="/guildes/<?= e($gid) ?>?action=unfreeze">Dégeler</a>
<?php else: ?>
    <a href="/guildes/<?= e($gid) ?>?action=freeze">Geler</a>
<?php endif; ?>
  </p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<?php if (in_array($form, ['rename', 'freeze', 'unfreeze'], true)): ?>
  <form method="post" action="/guildes/<?= e($gid) ?>/<?= e(['rename' => 'renommer', 'freeze' => 'geler', 'unfreeze' => 'degeler'][$form]) ?>">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <h3><?= e(['rename' => 'Renommer la guilde', 'freeze' => 'Geler la guilde', 'unfreeze' => 'Dégeler la guilde'][$form]) ?></h3>
<?php if ($form === 'rename'): ?>
    <div class="field">
      <label for="name">Nouveau nom (3 à 24 caractères, règles du jeu)</label>
      <input id="name" name="name" value="<?= e($name) ?>" maxlength="24" required>
    </div>
<?php elseif ($form === 'freeze'): ?>
    <p class="small">Geler : plus aucune action de jeu dans la guilde (rejoindre, inviter, donner, événement), sauf la quitter. Rien n’est effacé ni pris.</p>
<?php endif; ?>
    <div class="field">
      <label for="reason">Motif (5 caractères au moins)</label>
      <input id="reason" name="reason" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Confirmer</button>
  </form>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($g['status'] === 'dissolving'): ?>
<p class="alert warn" role="status">Dissolution approuvée : le jeu partage le stock et dissout la guilde dans la minute.</p>
<?php endif; ?>

<?php if ($open && ($canDissolve || ($canApprove && $dissolveReq !== null))): ?>
<section class="card narrow" aria-labelledby="g6">
  <h2 id="g6">Dissolution</h2>
<?php if ($dissolveReq !== null): ?>
  <p>Demandée par <?= e($dissolveReq['requester']) ?> le <?= e(substr((string) $dissolveReq['created_at'], 0, 16)) ?> (UTC), expire le <?= e(substr((string) $dissolveReq['expires_at'], 0, 16)) ?>. Motif : <?= e($dissolveReq['reason']) ?></p>
<?php if ((int) $dissolveReq['requested_by'] === $me): ?>
  <form method="post" action="/dissolutions/<?= e((string) $dissolveReq['id']) ?>/retirer">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <button type="submit" class="btn">Retirer ma demande</button>
  </form>
<?php elseif ($canApprove): ?>
  <p><a href="/dissolutions/<?= e((string) $dissolveReq['id']) ?>/decision">Examiner la demande</a></p>
<?php else: ?>
  <p class="small">Un autre compte autorisé doit l’approuver.</p>
<?php endif; ?>
<?php elseif ($canDissolve): ?>
  <p class="small">Dissoudre : la guilde disparaît, son nom est libéré. <?= e($g['status'] === 'frozen'
      ? 'Elle est gelée : son stock sera perdu, rien n’est partagé.'
      : 'Son stock est partagé entre les membres présents depuis ' . $shareDays . ' jours au moins, dans la place libre de leur stock ; le reste est perdu.') ?>
    Un autre compte doit approuver dans les 24 heures.</p>
<?php if ($form !== 'dissolve'): ?>
  <p><a href="/guildes/<?= e($gid) ?>?action=dissolve">Demander la dissolution</a></p>
<?php else: ?>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/guildes/<?= e($gid) ?>/dissoudre">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="dreason">Motif (5 caractères au moins)</label>
      <input id="dreason" name="reason" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Demander la dissolution</button>
  </form>
<?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>

<section class="card scroll" aria-labelledby="g3">
  <h2 id="g3">Membres (<?= e((string) count($members)) ?>)</h2>
<?php if ($members === []): ?>
  <p>Aucun membre.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Joueur</th><th scope="col">Rôle</th><th scope="col">Compte</th><th scope="col">Entré le (UTC)</th></tr></thead>
    <tbody>
<?php foreach ($members as $m): ?>
      <tr><td><?= e($m['username']) ?></td><td><?= e(Labels::guildRole((string) $m['role'])) ?></td><td><?= e(Labels::status((string) $m['status'])) ?></td><td class="small"><?= e(substr((string) $m['joined_at'], 0, 16)) ?></td></tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>

<section class="card scroll" aria-labelledby="g4">
  <h2 id="g4">Événements</h2>
<?php if ($events === []): ?>
  <p>Aucun événement.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">N°</th><th scope="col">État</th><th scope="col">Objectif figé</th><th scope="col">Ouvert (UTC)</th><th scope="col">Échéance (UTC)</th></tr></thead>
    <tbody>
<?php foreach ($events as $ev): ?>
      <tr>
        <td><?= e((string) $ev['id']) ?></td>
        <td><?= e(Labels::guildEvent((string) $ev['status'])) ?></td>
        <td class="small"><?= e((string) $ev['metal_target']) ?> métal, <?= e((string) $ev['analyses_target']) ?> analyse(s) ; <?= e((string) $ev['active_snapshot']) ?> actif(s)</td>
        <td class="small"><?= e(substr((string) $ev['opened_at'], 0, 16)) ?></td>
        <td class="small"><?= e(substr((string) $ev['expires_at'], 0, 16)) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>

<section class="card scroll" aria-labelledby="g5">
  <h2 id="g5">Historique (40 dernières lignes)</h2>
<?php if ($log === []): ?>
  <p>Aucune ligne.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Date (UTC)</th><th scope="col">Action</th><th scope="col">Par</th><th scope="col">Visé</th><th scope="col">Détail</th></tr></thead>
    <tbody>
<?php foreach ($log as $l): ?>
      <tr>
        <td class="small"><?= e(substr((string) $l['created_at'], 0, 16)) ?></td>
        <td><?= e(Labels::guildAction((string) $l['action'])) ?></td>
        <td><?= e($l['actor'] ?? ($l['detail'] === 'hq' ? 'Modération' : '—')) ?></td>
        <td><?= e($l['target'] ?? '—') ?></td>
        <td class="small"><?= e((string) ($l['detail'] ?? '')) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p><a href="/guildes">Retour à la liste</a></p>
</section>
