<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $x */
/** @var string|null $error */
?>
<section class="card narrow" aria-labelledby="t">
  <h1 id="t">Choisir un nouveau mot de passe</h1>
  <p>Compte : <strong><?= e($x['username']) ?></strong> (<?= e($x['role_name']) ?>). Étape suivante : le réenregistrement de votre second facteur, obligatoire.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/reinitialisation/mot-de-passe" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="password">Nouveau mot de passe (16 caractères minimum)</label>
      <input id="password" name="password" type="password" autocomplete="new-password" maxlength="128" required autofocus>
      <small>Ne réutilisez ni votre ancien mot de passe, ni celui du jeu.</small>
    </div>
    <div class="field">
      <label for="confirm">Confirmer le mot de passe</label>
      <input id="confirm" name="confirm" type="password" autocomplete="new-password" maxlength="128" required>
    </div>
    <button type="submit" class="btn">Enregistrer</button>
  </form>
</section>
