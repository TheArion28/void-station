<?php
declare(strict_types=1);

/** @var string $username */
/** @var string $roleName */
/** @var string $code */
/** @var int $hours */
?>
<h1>Invitation créée</h1>
<section class="card" aria-labelledby="t">
  <h2 id="t">Pour <?= e($username) ?> (<?= e($roleName) ?>)</h2>
  <p class="alert warn" role="status">Ce code <strong>ne sera plus jamais affiché</strong>. Transmettez-le à la personne par un canal que vous maîtrisez (en main propre, messagerie chiffrée). Il est valable <?= e((string) $hours) ?> heures et ne sert qu’une fois.</p>
  <p class="secret"><code><?= e($code) ?></code></p>
  <ol class="steps">
    <li>La personne ouvre la page <strong>/invitation</strong> du HQ.</li>
    <li>Elle y saisit ce code, puis choisit son mot de passe.</li>
    <li>Elle active enfin son second facteur : sans lui, aucun accès.</li>
  </ol>
  <p><a class="btn" href="/personnel">Retour au personnel</a></p>
</section>
