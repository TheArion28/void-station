<?php
declare(strict_types=1);

/** @var list<array> $rows */
/** @var int $page */
/** @var int $pages */
/** @var int $total */
?>
<h1>Journal d’audit</h1>
<p class="small">Ajout seul, chaîné et signé. Le contenu affiché (identifiants, User-Agent…) provient de l’extérieur : il est traité comme hostile et rendu en texte.</p>

<div class="card scroll">
  <table>
    <thead>
      <tr><th scope="col">#</th><th scope="col">Date (UTC)</th><th scope="col">Acteur</th><th scope="col">Action</th><th scope="col">Résultat</th><th scope="col">Cible</th><th scope="col">IP</th><th scope="col">Détails</th></tr>
    </thead>
    <tbody>
<?php foreach ($rows as $r): ?>
      <tr class="res-<?= e($r['result']) ?>">
        <td><?= e((string) $r['seq']) ?></td>
        <td><?= e(substr((string) $r['created_at'], 0, 19)) ?></td>
        <td><?= e($r['actor'] ?? '—') ?><?= $r['role'] !== null ? ' (' . e($r['role']) . ')' : '' ?></td>
        <td><code><?= e($r['action']) ?></code></td>
        <td><?= e($r['result']) ?></td>
        <td><?= e(trim(($r['target_type'] ?? '') . ' ' . ($r['target_id'] ?? '')) ?: '—') ?></td>
        <td><?= e($r['ip']) ?></td>
        <td class="small"><?= e($r['details'] ?? '') ?><?php if ($r['ua'] !== null): ?><br><span class="muted"><?= e($r['ua']) ?></span><?php endif; ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
</div>

<nav class="pager" aria-label="Pagination">
<?php if ($page > 1): ?>
  <a href="/journal?page=<?= e((string) ($page - 1)) ?>">« Plus récent</a>
<?php endif; ?>
  <span>Page <?= e((string) $page) ?> / <?= e((string) $pages) ?> · <?= e((string) $total) ?> entrées</span>
<?php if ($page < $pages): ?>
  <a href="/journal?page=<?= e((string) ($page + 1)) ?>">Plus ancien »</a>
<?php endif; ?>
</nav>
