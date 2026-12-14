<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $p */
/** @var string|null $error */
/** @var string $minutes */
/** @var string $reason */
?>
<h1>Panne de réacteur</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e($p['username']) ?></h2>
  <p>Le réacteur de ce joueur passera à <strong>15 UP</strong> au lieu de 30 pendant la durée choisie. La batterie compense d’abord (environ une heure d’autonomie pour l’extracteur) ; au-delà, l’éclairage puis l’extracteur sont délestés. <strong>Aucun métal ne se rattrape</strong> pendant le délestage.</p>
  <p>Cette demande sera <strong>soumise à un autre compte autorisé</strong> : vous ne pouvez pas l’approuver vous-même. Elle expire au bout de 24 heures.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/pannes/joueur/<?= e((string) $p['id']) ?>">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="minutes">Durée en minutes (multiple de 10, de 10 à 180)</label>
      <input id="minutes" name="minutes" type="text" inputmode="numeric" value="<?= e($minutes) ?>" maxlength="3" autocomplete="off" required>
    </div>
    <div class="field">
      <label for="reason">Motif (5 à 255 caractères)</label>
      <input id="reason" name="reason" type="text" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Déposer la demande</button>
  </form>
  <p><a href="/pannes">Annuler</a></p>
</section>
