<?php
declare(strict_types=1);

/** @var string $username */
/** @var string $code */
/** @var int $hours */
?>
<h1>Réinitialisation approuvée</h1>
<section class="card" aria-labelledby="t">
  <h2 id="t">Pour <?= e($username) ?></h2>
  <p>Le mot de passe, le second facteur et les codes de secours de ce compte sont invalidés. Ses sessions sont fermées.</p>
  <p class="alert warn" role="status">Ce code <strong>ne sera plus jamais affiché</strong>. Transmettez-le à la personne par un canal que vous maîtrisez (en main propre, messagerie chiffrée). Il est valable <?= e((string) $hours) ?> heures et ne sert qu’une fois.</p>
  <p class="secret"><code><?= e($code) ?></code></p>
  <ol class="steps">
    <li>La personne ouvre la page <strong>/reinitialisation</strong> du HQ.</li>
    <li>Elle y saisit ce code, puis choisit un nouveau mot de passe.</li>
    <li>Elle réenregistre enfin son second facteur : sans lui, aucun accès.</li>
  </ol>
  <p><a class="btn" href="/personnel">Retour au personnel</a></p>
</section>
