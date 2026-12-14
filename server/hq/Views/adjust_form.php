<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $p */
/** @var string|null $error */
/** @var string $delta */
/** @var string $reason */
/** @var int $max */
/** @var int $dailyMax */
?>
<h1>Ajustement de métal</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e($p['username']) ?> (métal actuel : <?= e((string) $p['metal']) ?>)</h2>
  <p>Cette demande sera <strong>soumise à un autre compte autorisé</strong> : vous ne pouvez pas l’approuver vous-même. Une fois approuvée, c’est le <strong>jeu</strong> qui l’applique, en revérifiant les limites. Elle expire au bout de 24 heures.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/economie/joueur/<?= e((string) $p['id']) ?>/ajustement">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="delta">Variation de métal (entier, <?= e((string) $max) ?> au maximum en valeur absolue)</label>
      <input id="delta" name="delta" type="text" inputmode="numeric" value="<?= e($delta) ?>" maxlength="5" autocomplete="off" required>
      <small>Positif pour créditer, négatif pour débiter. Le solde final doit rester compris entre 0 et la capacité de stockage. Total quotidien limité à <?= e((string) $dailyMax) ?>.</small>
    </div>
    <div class="field">
      <label for="reason">Motif (5 à 255 caractères)</label>
      <input id="reason" name="reason" type="text" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Déposer la demande</button>
  </form>
  <p><a href="/economie/joueur/<?= e((string) $p['id']) ?>">Annuler</a></p>
</section>
