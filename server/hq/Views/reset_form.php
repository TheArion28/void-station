<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $target */
/** @var string|null $error */
/** @var string $reason */
?>
<h1>Réinitialiser un membre</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e($target['username']) ?> (<?= e($target['role_name']) ?>)</h2>
  <p>À utiliser quand la personne a perdu son mot de passe <strong>et</strong> son second facteur. Cette demande sera <strong>soumise à un autre compte autorisé</strong> : vous ne pouvez pas l’approuver vous-même. Elle expire au bout de 24 heures.</p>
  <p>À l’approbation : le mot de passe, le second facteur et les codes de secours du compte sont invalidés, ses sessions sont fermées, et un code à usage unique s’affiche une seule fois à l’approbateur.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/personnel/<?= e((string) $target['id']) ?>/reinitialiser">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="reason">Motif (5 à 255 caractères)</label>
      <input id="reason" name="reason" type="text" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Déposer la demande</button>
  </form>
  <p><a href="/personnel">Annuler</a></p>
</section>
