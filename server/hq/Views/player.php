<?php
declare(strict_types=1);

use App\Game\StorageRules;
use Hq\Labels;
use Hq\Security\Rbac;

/** @var array $p */
/** @var list<array> $entries */
/** @var array|null $openAdj */
/** @var bool $canRequest */
?>
<h1>Joueur : <?= e($p['username']) ?></h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<section class="card" aria-labelledby="p1">
  <h2 id="p1">Compte</h2>
  <dl>
    <dt>Statut</dt><dd><?= e(Labels::status((string) $p['status'])) ?></dd>
    <dt>Créé le (UTC)</dt><dd><?= e(substr((string) $p['created_at'], 0, 16)) ?></dd>
    <dt>Dernière connexion (UTC)</dt><dd><?= e($p['last_login_at'] === null ? '—' : substr((string) $p['last_login_at'], 0, 16)) ?></dd>
    <dt>Métal inscrit au registre</dt><dd><?= e($p['metal'] === null ? '—' : (string) $p['metal']) ?></dd>
    <dt>Écritures du registre</dt><dd><?= e((string) ($p['seq'] ?? 0)) ?></dd>
<?php $lvl = (int) ($p['storage_level'] ?? 1); ?>
    <dt>Stock (lecture seule)</dt><dd>niveau <?= e((string) $lvl) ?> sur <?= e((string) StorageRules::MAX_LEVEL) ?>, capacité <?= e((string) StorageRules::capacity($lvl)) ?> métal<?= $p['storage_target'] === null ? '' : e(' ; travaux vers le niveau ' . (int) $p['storage_target'] . ', fin le ' . substr((string) $p['storage_ready_at'], 0, 16) . ' (UTC)') ?></dd>
  </dl>
<?php if ($openAdj !== null): ?>
  <p class="alert warn" role="status">Un ajustement est déjà en cours pour ce joueur (<?= e(((int) $openAdj['delta'] > 0 ? '+' : '') . $openAdj['delta']) ?>, <?= e(Labels::status((string) $openAdj['status'])) ?>).</p>
<?php elseif ($canRequest && $p['status'] === 'active' && $p['metal'] !== null): ?>
  <p><a class="btn" href="/economie/joueur/<?= e((string) $p['id']) ?>/ajustement">Demander un ajustement de métal</a></p>
<?php endif; ?>
<?php if ($p['status'] === 'active' && $p['metal'] !== null && Rbac::can('hq.station.fault.request')): ?>
  <p><a class="btn" href="/pannes/joueur/<?= e((string) $p['id']) ?>">Déclencher une panne de réacteur</a></p>
<?php endif; ?>
  <p class="small">Le joueur voit en plus l’extraction des dernières minutes, pas encore inscrite au registre (moins de 10 minutes de production). Elle est inscrite avant tout ajustement du personnel.</p>
  <p class="small">Les adresses e-mail et les mots de passe des joueurs ne sont pas accessibles depuis le HQ.</p>
</section>

<section class="card scroll" aria-labelledby="p2">
  <h2 id="p2">Registre (20 dernières écritures)</h2>
<?php if ($entries === []): ?>
  <p>Aucune écriture.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">#</th><th scope="col">Date (UTC)</th><th scope="col">Motif</th><th scope="col">Variation</th><th scope="col">Solde</th><th scope="col">Origine</th></tr></thead>
    <tbody>
<?php foreach ($entries as $en): ?>
      <tr>
        <td><?= e((string) $en['seq']) ?></td>
        <td><?= e(substr((string) $en['created_at'], 0, 19)) ?></td>
        <td><?= e(Labels::ledgerReason((string) $en['reason'])) ?></td>
        <td><?= e(((int) $en['delta'] > 0 ? '+' : '') . $en['delta']) ?></td>
        <td><?= e((string) $en['balance_after']) ?></td>
        <td><?= e(Labels::actor((string) $en['actor'])) ?><?= $en['staff_name'] !== null ? ' (' . e($en['staff_name']) . ')' : '' ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p><a href="/economie">Retour à l’économie</a></p>
</section>
