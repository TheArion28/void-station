<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $inv */
/** @var string|null $error */
?>
<section class="card narrow" aria-labelledby="t">
  <h1 id="t">Choisir votre mot de passe</h1>
  <p>Compte : <strong><?= e($inv['username']) ?></strong> (<?= e($inv['role_name']) ?>). Étape suivante : l’activation de votre second facteur, obligatoire.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/invitation/mot-de-passe" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="password">Mot de passe (16 caractères minimum)</label>
      <input id="password" name="password" type="password" autocomplete="new-password" maxlength="128" required autofocus>
      <small>Utilisez un mot de passe que vous n’employez nulle part ailleurs, <strong>surtout pas celui du jeu</strong>.</small>
    </div>
    <div class="field">
      <label for="confirm">Confirmer le mot de passe</label>
      <input id="confirm" name="confirm" type="password" autocomplete="new-password" maxlength="128" required>
    </div>
    <button type="submit" class="btn">Enregistrer</button>
  </form>
</section>
