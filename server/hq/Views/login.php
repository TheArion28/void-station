<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var string|null $error */
?>
<section class="card narrow" aria-labelledby="t">
  <h1 id="t">Connexion</h1>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/connexion" autocomplete="on">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="identifier">Identifiant</label>
      <input id="identifier" name="identifier" type="text" autocomplete="username" maxlength="190" required autofocus>
    </div>
    <div class="field">
      <label for="password">Mot de passe</label>
      <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
    </div>
    <div class="field">
      <label for="code">Code à 6 chiffres, ou code de secours</label>
      <input id="code" name="code" type="text" inputmode="text" autocomplete="one-time-code" maxlength="40">
      <small>Premier accès : laissez ce champ vide, l’activation du second facteur vous sera proposée.</small>
    </div>
    <button type="submit" class="btn">Se connecter</button>
  </form>
</section>
