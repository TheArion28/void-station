<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var array $staff */
/** @var list<array> $list */
/** @var list<array> $invitations */
/** @var list<array> $requests */
/** @var bool $canInvite */
/** @var bool $canRequest */
/** @var bool $canApprove */
/** @var bool $canDisable */
/** @var list<array> $resets */
/** @var bool $canResetRequest */
/** @var bool $canResetApprove */
?>
<h1>Personnel</h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<?php if ($canInvite): ?>
<p><a class="btn" href="/personnel/inviter">Inviter un membre</a></p>
<?php endif; ?>

<section class="card scroll" aria-labelledby="s1">
  <h2 id="s1">Comptes</h2>
  <table>
    <thead><tr><th scope="col">Identifiant</th><th scope="col">Grade</th><th scope="col">Statut</th><th scope="col">Dernière connexion (UTC)</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($list as $s): ?>
      <tr>
        <td><?= e($s['username']) ?><br><span class="muted"><?= e($s['email']) ?></span></td>
        <td><?= e($s['role_name']) ?></td>
        <td><?= e(Labels::status((string) $s['status'])) ?></td>
        <td><?= e($s['last_login_at'] ?? '—') ?></td>
        <td>
<?php if ($canRequest && $s['can_role']): ?>
          <a href="/personnel/<?= e((string) $s['id']) ?>/grade">Changer le grade</a>
<?php endif; ?>
<?php if ($canResetRequest && $s['can_reset']): ?>
          <a href="/personnel/<?= e((string) $s['id']) ?>/reinitialiser">Réinitialiser</a>
<?php endif; ?>
<?php if ($canDisable && $s['can_disable']): ?>
          <a href="/personnel/<?= e((string) $s['id']) ?>/desactiver">Désactiver</a>
<?php endif; ?>
<?php if (!empty($s['bg'])): ?>
          <span class="muted">Compte de secours : géré uniquement par la commande SSH</span>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  <p class="small">Vous ne pouvez agir que sur un grade strictement inférieur au vôtre, jamais sur vous-même.</p>
</section>

<section class="card" aria-labelledby="s2">
  <h2 id="s2">Changements de grade en attente</h2>
<?php if ($requests === []): ?>
  <p>Aucune demande en attente.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Compte</th><th scope="col">Changement</th><th scope="col">Motif</th><th scope="col">Demandé par</th><th scope="col">Expire (UTC)</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($requests as $q): ?>
      <tr>
        <td><?= e($q['target_name']) ?></td>
        <td><?= e($q['from_name']) ?> → <?= e($q['to_name']) ?></td>
        <td class="small"><?= e($q['reason']) ?></td>
        <td><?= e($q['requested_by_name']) ?></td>
        <td><?= e(substr((string) $q['expires_at'], 0, 16)) ?></td>
        <td>
<?php if ($q['mine'] && $canRequest): ?>
          <form method="post" action="/personnel/demande/<?= e((string) $q['id']) ?>/retirer" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button type="submit" class="btn small">Retirer ma demande</button>
          </form>
<?php elseif (!$q['mine'] && $canApprove): ?>
          <a href="/personnel/demande/<?= e((string) $q['id']) ?>/decision">Examiner</a>
<?php else: ?>
          <span class="muted">—</span>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Une demande doit être approuvée par un autre compte que celui qui l’a déposée.</p>
</section>

<section class="card" aria-labelledby="s4">
  <h2 id="s4">Réinitialisations en attente</h2>
<?php if ($resets === []): ?>
  <p>Aucune réinitialisation en attente.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Compte</th><th scope="col">Motif</th><th scope="col">Demandé par</th><th scope="col">Expire (UTC)</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($resets as $x): ?>
      <tr>
        <td><?= e($x['target_name']) ?></td>
        <td class="small"><?= e($x['reason']) ?></td>
        <td><?= e($x['requested_by_name']) ?></td>
        <td><?= e(substr((string) $x['expires_at'], 0, 16)) ?></td>
        <td>
<?php if ($x['mine'] && $canResetRequest): ?>
          <form method="post" action="/personnel/reinitialisation/<?= e((string) $x['id']) ?>/retirer" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button type="submit" class="btn small">Retirer ma demande</button>
          </form>
<?php elseif (!$x['mine'] && $canResetApprove): ?>
          <a href="/personnel/reinitialisation/<?= e((string) $x['id']) ?>/decision">Examiner</a>
<?php else: ?>
          <span class="muted">—</span>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Une réinitialisation doit être approuvée par un autre compte que celui qui l’a demandée. Le fondateur ne peut pas être réinitialisé ici.</p>
</section>

<section class="card" aria-labelledby="s3">
  <h2 id="s3">Invitations en cours</h2>
<?php if ($invitations === []): ?>
  <p>Aucune invitation en cours.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Identifiant</th><th scope="col">Grade</th><th scope="col">Invité par</th><th scope="col">Expire (UTC)</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($invitations as $i): ?>
      <tr>
        <td><?= e($i['username']) ?><br><span class="muted"><?= e($i['email']) ?></span></td>
        <td><?= e($i['role_name']) ?></td>
        <td><?= e($i['invited_by_name']) ?></td>
        <td><?= e(substr((string) $i['expires_at'], 0, 16)) ?></td>
        <td>
<?php if ($canInvite): ?>
          <form method="post" action="/personnel/invitation/<?= e((string) $i['id']) ?>/revoquer" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button type="submit" class="btn small">Révoquer</button>
          </form>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>
