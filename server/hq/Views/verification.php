<?php
declare(strict_types=1);

/** @var list<string> $errors */
/** @var int $total */
?>
<h1>Intégrité du journal</h1>
<section class="card">
<?php if ($errors === []): ?>
  <p class="ok" role="status">Journal intègre : <?= e((string) $total) ?> entrées vérifiées (chaînage et signatures).</p>
<?php else: ?>
  <p class="alert" role="alert">Anomalies détectées : le journal a été modifié ou une entrée manque.</p>
  <ul>
<?php foreach (array_slice($errors, 0, 50) as $err): ?>
    <li><code><?= e($err) ?></code></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>
  <p class="small">Cette vérification est elle-même journalisée.</p>
</section>
