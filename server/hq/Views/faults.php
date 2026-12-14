<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var list<array> $open */
/** @var list<array> $history */
/** @var bool $canRequest */
/** @var bool $canApprove */
?>
<h1>Pannes de réacteur</h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<section class="card scroll" aria-labelledby="f1">
  <h2 id="f1">Pannes en cours ou demandées</h2>
<?php if ($open === []): ?>
  <p>Aucune panne en cours ni demandée.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Joueur</th><th scope="col">Durée</th><th scope="col">Motif</th><th scope="col">État</th><th scope="col">Demandée par</th><th scope="col">Actions</th></tr></thead>
    <tbody>
<?php foreach ($open as $o): ?>
      <tr>
        <td><?= e($o['player']) ?></td>
        <td><?= e((string) $o['duration_min']) ?> min</td>
        <td class="small"><?= e($o['reason']) ?></td>
        <td>
<?php if ($o['status'] === 'pending'): ?>
          En attente d’approbation<br><span class="muted">Expire (UTC) : <?= e(substr((string) $o['expires_at'], 0, 16)) ?></span>
<?php elseif ((int) $o['started'] === 1): ?>
          En cours<br><span class="muted">Fin dans <?= e((string) max(0, intdiv((int) $o['left_s'], 60))) ?> min</span>
<?php else: ?>
          Approuvée : activation par le jeu…
<?php endif; ?>
        </td>
        <td><?= e($o['requester']) ?></td>
        <td>
<?php if ($o['status'] === 'pending' && $o['mine'] && $canRequest): ?>
          <form method="post" action="/pannes/<?= e((string) $o['id']) ?>/retirer" class="inline">
            <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
            <button type="submit" class="btn small">Retirer ma demande</button>
          </form>
<?php elseif ($o['status'] === 'pending' && !$o['mine'] && $canApprove): ?>
          <a href="/pannes/<?= e((string) $o['id']) ?>/decision">Examiner</a>
<?php else: ?>
          <span class="muted">—</span>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Durée : un multiple de 10 minutes, de 10 à 180. Une panne se termine seule à l’issue de sa durée. Une demande doit être approuvée par un autre compte que celui qui l’a déposée ; c’est ensuite le jeu qui l’active.</p>
  <p class="small">Pour déclencher une panne, ouvrez la fiche du joueur depuis la page Économie.</p>
</section>

<section class="card scroll" aria-labelledby="f2">
  <h2 id="f2">Historique</h2>
<?php if ($history === []): ?>
  <p>Aucune panne traitée.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">#</th><th scope="col">Joueur</th><th scope="col">Durée</th><th scope="col">Motif</th><th scope="col">Résultat</th><th scope="col">Demandée par</th><th scope="col">Décidée par</th></tr></thead>
    <tbody>
<?php foreach ($history as $h): ?>
      <tr class="<?= $h['status'] === 'failed' ? 'res-error' : '' ?>">
        <td><?= e((string) $h['id']) ?></td>
        <td><?= e($h['player']) ?></td>
        <td><?= e((string) $h['duration_min']) ?> min</td>
        <td class="small"><?= e($h['reason']) ?></td>
        <td><?= e($h['status'] === 'approved' ? 'Terminée' : Labels::status((string) $h['status'])) ?><?php if ($h['result_code'] !== null): ?><br><span class="muted"><?= e(Labels::applyResult((string) $h['result_code'])) ?></span><?php endif; ?></td>
        <td><?= e($h['requester']) ?></td>
        <td><?= e($h['decider'] ?? '—') ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>
