<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var list<array> $rows */
/** @var list<array> $pending */
/** @var list<array> $history */
/** @var bool $canRequest */
/** @var bool $canApprove */
/** @var string|null $error */
/** @var string|null $form */
/** @var string $value */
/** @var string $reason */
?>
<h1>Réglages du jeu</h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<section class="card scroll" aria-labelledby="s1">
  <h2 id="s1">Valeurs en vigueur</h2>
  <p class="small">Un changement s’applique aux actions suivantes du jeu, jamais aux objectifs déjà figés (événement ouvert) ni aux débits déjà inscrits. Il demande l’approbation d’un autre compte.</p>
  <table>
    <thead><tr><th scope="col">Réglage</th><th scope="col">Valeur</th><th scope="col">Bornes</th><th scope="col">Dernier changement</th><th scope="col">Action</th></tr></thead>
    <tbody>
<?php foreach ($rows as $r): ?>
      <tr>
        <td><?= e(Labels::tunable((string) $r['name'])) ?><br><code class="small"><?= e($r['name']) ?></code></td>
        <td><strong><?= e((string) $r['int_value']) ?></strong></td>
        <td class="small"><?= e((string) $r['min_value']) ?> à <?= e((string) $r['max_value']) ?></td>
        <td class="small"><?= e(substr((string) $r['updated_at'], 0, 16)) ?> (UTC), <?= e($r['updated_by']) ?></td>
        <td><?php if ($canRequest): ?><a href="/reglages?reglage=<?= e($r['name']) ?>">Demander un changement</a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
</section>

<?php if ($canRequest && $form !== null): ?>
<section class="card narrow" aria-labelledby="s2">
  <h2 id="s2">Changer : <?= e(Labels::tunable($form)) ?></h2>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/reglages/<?= e($form) ?>">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="value">Nouvelle valeur (un entier dans les bornes)</label>
      <input id="value" name="value" value="<?= e($value) ?>" inputmode="numeric" maxlength="10" required>
    </div>
    <div class="field">
      <label for="reason">Motif (5 caractères au moins)</label>
      <input id="reason" name="reason" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Déposer la demande</button>
  </form>
  <p><a href="/reglages">Annuler</a></p>
</section>
<?php elseif ($error !== null): ?>
<p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>

<section class="card scroll" aria-labelledby="s3">
  <h2 id="s3">Demandes en attente</h2>
<?php if ($pending === []): ?>
  <p>Aucune demande en attente.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Réglage</th><th scope="col">Changement</th><th scope="col">Motif</th><th scope="col">Demandée par</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($pending as $p): ?>
      <tr>
        <td><?= e(Labels::tunable((string) $p['name'])) ?></td>
        <td><?= e((string) $p['old_value']) ?> → <strong><?= e((string) $p['new_value']) ?></strong></td>
        <td class="small"><?= e($p['reason']) ?></td>
        <td><?= e($p['requester']) ?><br><span class="muted">Expire (UTC) : <?= e(substr((string) $p['expires_at'], 0, 16)) ?></span></td>
        <td>
<?php if ($p['mine'] && $canRequest): ?>
          <form method="post" action="/reglages/demande/<?= e((string) $p['id']) ?>/retirer" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button type="submit" class="btn small">Retirer ma demande</button>
          </form>
<?php elseif (!$p['mine'] && $canApprove): ?>
          <a href="/reglages/demande/<?= e((string) $p['id']) ?>/decision">Examiner</a>
<?php else: ?>
          <span class="muted">—</span>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>

<section class="card scroll" aria-labelledby="s4">
  <h2 id="s4">Historique (30 dernières demandes)</h2>
<?php if ($history === []): ?>
  <p>Aucune demande traitée.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Réglage</th><th scope="col">Changement</th><th scope="col">État</th><th scope="col">Demandée par</th><th scope="col">Décidée par</th><th scope="col">Le (UTC)</th></tr></thead>
    <tbody>
<?php foreach ($history as $h): ?>
      <tr>
        <td><?= e(Labels::tunable((string) $h['name'])) ?></td>
        <td><?= e((string) $h['old_value']) ?> → <?= e((string) $h['new_value']) ?></td>
        <td><?= e(Labels::tunableStatus((string) $h['status'])) ?></td>
        <td><?= e($h['requester']) ?></td>
        <td><?= e($h['decider'] ?? '—') ?></td>
        <td class="small"><?= e(substr((string) $h['decided_at'], 0, 16)) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>
