<?php
declare(strict_types=1);

/** @var string $username */
/** @var list<string> $codes */
?>
<section class="card" aria-labelledby="t">
  <h1 id="t">Codes de secours</h1>
  <p class="alert warn" role="status">Ces 10 codes ne seront <strong>plus jamais affichés</strong>. Chacun ne sert qu’une fois, à la place du code à 6 chiffres. Conservez-les hors de cet ordinateur (gestionnaire de mots de passe ou papier rangé).</p>
  <ol class="codes">
<?php foreach ($codes as $code): ?>
    <li><code><?= e($code) ?></code></li>
<?php endforeach; ?>
  </ol>
  <p><a class="btn" href="/">J’ai enregistré mes codes, continuer</a></p>
</section>
