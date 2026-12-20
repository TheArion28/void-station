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
/** @var string|null $error */
/** @var string $form */
/** @var string $name */
/** @var string $reason */
$gid = (string) $g['id'];
$open = $g['status'] !== 'dissolved';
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
<?php if ($form !== ''): ?>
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
