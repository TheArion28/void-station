<?php
declare(strict_types=1);

use Hq\Labels;

/** @var array $staff */
/** @var list<array> $permissions */
/** @var string $sessionStart */
/** @var array<string,int> $events */
/** @var array<string,int> $players */
/** @var array<string,int> $jobs */
/** @var int $metal */
/** @var int $auditSeq */
/** @var array|null $economy */
/** @var array|null $breakglass */
/** @var list<array> $alerts */
?>
<h1>Tableau de bord</h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<section class="grid">
  <div class="card" aria-labelledby="c1">
    <h2 id="c1">Mon compte</h2>
    <dl>
      <dt>Identifiant</dt><dd><?= e($staff['username']) ?></dd>
      <dt>Grade</dt><dd><?= e($staff['role_name']) ?></dd>
      <dt>Session ouverte</dt><dd><?= e($sessionStart) ?></dd>
      <dt>Dernière connexion</dt><dd><?= e($staff['last_login_at'] ?? '—') ?> UTC</dd>
    </dl>
    <p class="small">Session : 15 minutes d’inactivité, 8 heures au maximum, liée à votre appareil.</p>
  </div>

  <div class="card" aria-labelledby="c2">
    <h2 id="c2">Sécurité (24 h)</h2>
<?php if ($events === []): ?>
    <p>Aucun événement de sécurité.</p>
<?php else: ?>
    <dl>
<?php foreach ($events as $type => $n): ?>
      <dt><?= e(Labels::event((string) $type)) ?></dt><dd><?= e((string) $n) ?></dd>
<?php endforeach; ?>
    </dl>
<?php endif; ?>
    <p class="small">Entrées du journal d’audit : <?= e((string) $auditSeq) ?></p>
  </div>

  <div class="card" aria-labelledby="c3">
    <h2 id="c3">Jeu</h2>
    <dl>
<?php foreach ($players as $status => $n): ?>
      <dt>Comptes <?= e(Labels::playerStatus((string) $status)) ?></dt><dd><?= e((string) $n) ?></dd>
<?php endforeach; ?>
      <dt>Métal en circulation</dt><dd><?= e((string) $metal) ?></dd>
<?php foreach ($jobs as $status => $n): ?>
      <dt>E-mails <?= e(Labels::mailStatus((string) $status)) ?></dt><dd><?= e((string) $n) ?></dd>
<?php endforeach; ?>
    </dl>
  </div>

  <div class="card" aria-labelledby="c6">
    <h2 id="c6">Compte de secours</h2>
<?php if ($breakglass === null): ?>
    <p>Non créé. Il se crée et se gère uniquement par la commande SSH (voir COMPTE-DE-SECOURS.md).</p>
<?php else: ?>
<?php if ($breakglass['anomalies'] !== []): ?>
    <p class="alert" role="alert">Scellé altéré : <?= e(implode(' ; ', array_map([Labels::class, 'breakglassAnomaly'], $breakglass['anomalies']))) ?>. Ouverture impossible avant une rotation.</p>
<?php endif; ?>
    <dl>
      <dt>État</dt><dd><?= e(Labels::breakglassState((string) $breakglass['state'])) ?></dd>
<?php if ($breakglass['live']): ?>
      <dt>Fermeture automatique</dt><dd><?= e(substr((string) $breakglass['expires_at'], 0, 16)) ?> UTC</dd>
      <dt>Motif de l’ouverture</dt><dd><?= e((string) $breakglass['open_reason']) ?></dd>
<?php endif; ?>
      <dt>Génération du scellé</dt><dd><?= e((string) $breakglass['generation']) ?> (scellé le <?= e(substr((string) $breakglass['sealed_at'], 0, 16)) ?> UTC)</dd>
<?php if ($breakglass['closed_at'] !== null): ?>
      <dt>Dernière fermeture</dt><dd><?= e(substr((string) $breakglass['closed_at'], 0, 16)) ?> UTC (<?= e(Labels::breakglassCause((string) $breakglass['close_cause'])) ?>)</dd>
<?php endif; ?>
      <dt>Codes de secours restants</dt><dd><?= e((string) $breakglass['codes_left']) ?></dd>
    </dl>
<?php endif; ?>
    <p class="small">Désactivé en permanence. Ouvert uniquement par la commande SSH, 5 à 120 minutes, puis refermé seul.</p>
  </div>

<?php if ($economy !== null): ?>
  <div class="card" aria-labelledby="c5">
    <h2 id="c5">Registre du métal</h2>
<?php $r = $economy['recon']; ?>
<?php if ($r === null): ?>
    <p>Aucun rapprochement effectué pour l’instant (il tourne chaque jour après 03:00 UTC).</p>
<?php else: ?>
    <dl>
      <dt>Dernier rapprochement</dt><dd><?= e(substr((string) $r['started_at'], 0, 16)) ?> UTC</dd>
      <dt>Résultat</dt><dd><?= e(Labels::recon((string) $r['status'])) ?></dd>
      <dt>Portefeuilles vérifiés</dt><dd><?= e((string) $r['wallets_checked']) ?></dd>
      <dt>Anomalies</dt><dd><?= e((string) $r['anomalies']) ?></dd>
    </dl>
<?php if ($r['status'] !== 'ok'): ?>
    <p class="alert" role="alert">Le dernier rapprochement n’est pas conforme. Détail dans la page Économie.</p>
<?php endif; ?>
<?php endif; ?>
    <dl>
      <dt>Ajustements en cours</dt><dd><?= e((string) $economy['open']) ?></dd>
    </dl>
<?php if ($economy['unbacked'] > 0): ?>
    <p class="alert" role="alert">Ajustements appliqués sans approbation journalisée : <?= e((string) $economy['unbacked']) ?>.</p>
<?php endif; ?>
  </div>
<?php endif; ?>
</section>

<section class="card scroll" aria-labelledby="c7">
  <h2 id="c7">Alertes du HQ (10 dernières)</h2>
<?php if ($alerts === []): ?>
  <p>Aucune alerte.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Date (UTC)</th><th scope="col">Niveau</th><th scope="col">Événement</th><th scope="col">Message</th><th scope="col">E-mail</th></tr></thead>
    <tbody>
<?php foreach ($alerts as $a): ?>
      <tr><td><?= e(substr((string) $a['created_at'], 0, 16)) ?></td><td><?= e(Labels::alertLevel((string) $a['level'])) ?></td><td><?= e(Labels::alertKind((string) $a['kind'])) ?></td><td><?= e((string) $a['message']) ?></td><td><?= e(Labels::alertMail((string) $a['mail_state'])) ?></td></tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="small">Les alertes sont envoyées par e-mail par le jeu (ALERT_EMAIL). Elles ne peuvent être ni modifiées ni supprimées depuis le HQ.</p>
</section>

<section class="card" aria-labelledby="c4">
  <h2 id="c4">Mes permissions</h2>
  <table>
    <thead><tr><th scope="col">Permission</th><th scope="col">Classe</th><th scope="col">Description</th></tr></thead>
    <tbody>
<?php foreach ($permissions as $p): ?>
      <tr><td><code><?= e($p['slug']) ?></code></td><td><?= e($p['class']) ?></td><td><?= e(Labels::permission((string) $p['slug'], (string) $p['description'])) ?></td></tr>
<?php endforeach; ?>
    </tbody>
  </table>
  <p class="small">Classes : A standard. B ressaisie du mot de passe et du code. C ressaisie, puis approbation par un autre compte.</p>
</section>
