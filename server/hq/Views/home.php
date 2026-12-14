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
