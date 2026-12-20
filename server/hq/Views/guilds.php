<?php
declare(strict_types=1);

use Hq\Labels;

/** @var list<array> $rows */
/** @var string $q */
?>
<h1>Guildes</h1>

<?php if ($flash !== null): ?>
<p class="alert warn" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<section class="card scroll" aria-labelledby="g1">
  <h2 id="g1">Toutes les guildes (les gelées d’abord, 100 au plus)</h2>
  <form method="get" action="/guildes" class="inline">
    <label for="q">Nom contient</label>
    <input id="q" name="q" value="<?= e($q) ?>" maxlength="24">
    <button type="submit" class="btn small">Chercher</button>
  </form>
<?php if ($rows === []): ?>
  <p>Aucune guilde.</p>
<?php else: ?>
  <table>
    <thead><tr><th scope="col">Guilde</th><th scope="col">État</th><th scope="col">Entrée</th><th scope="col">Membres</th><th scope="col">Stock</th><th scope="col">Événement</th><th scope="col">Fondée par</th><th scope="col">Créée (UTC)</th></tr></thead>
    <tbody>
<?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="/guildes/<?= e((string) $r['id']) ?>"><?= e($r['name']) ?></a></td>
        <td><?= e(Labels::guildStatus((string) $r['status'])) ?></td>
        <td><?= e(Labels::guildMode((string) $r['join_mode'])) ?></td>
        <td><?= e((string) $r['members']) ?></td>
        <td><?= e((string) $r['metal']) ?> métal</td>
        <td><?= e($r['event'] === null ? '—' : Labels::guildEvent((string) $r['event'])) ?></td>
        <td><?= e($r['creator']) ?></td>
        <td class="small"><?= e(substr((string) $r['created_at'], 0, 16)) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>
