<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $q */
/** @var string|null $error */
?>
<h1>Décision sur une panne</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e($q['player']) ?> : panne de <?= e((string) $q['duration_min']) ?> minutes</h2>
  <dl>
    <dt>Demandée par</dt><dd><?= e($q['requester']) ?></dd>
    <dt>Motif</dt><dd><?= e($q['reason']) ?></dd>
    <dt>Expire (UTC)</dt><dd><?= e(substr((string) $q['expires_at'], 0, 16)) ?></dd>
  </dl>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/pannes/<?= e((string) $q['id']) ?>/decision">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <fieldset class="stepup">
      <legend>Votre décision</legend>
      <div class="field">
        <label><input type="radio" name="decision" value="approve" required> Approuver (le jeu l’active dans la minute)</label>
        <label><input type="radio" name="decision" value="reject"> Refuser</label>
      </div>
    </fieldset>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Valider ma décision</button>
  </form>
  <p><a href="/pannes">Annuler</a></p>
</section>
