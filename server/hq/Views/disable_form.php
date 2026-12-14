<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $target */
/** @var string|null $error */
?>
<h1>Désactiver un compte</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e($target['username']) ?> (<?= e($target['role_name']) ?>)</h2>
  <p>Le compte ne pourra plus se connecter, et <strong>toutes ses sessions se fermeront immédiatement</strong>. L’action est journalisée.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/personnel/<?= e((string) $target['id']) ?>/desactiver">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Désactiver le compte</button>
  </form>
  <p><a href="/personnel">Annuler</a></p>
</section>
