<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var string $username */
/** @var string $secret */
/** @var string $uri */
/** @var string|null $error */
?>
<section class="card" aria-labelledby="t">
  <h1 id="t">Activez votre second facteur</h1>
  <p>Compte : <strong><?= e($username) ?></strong>. Le second facteur est <strong>obligatoire</strong> : sans lui, aucun accès au HQ.</p>
  <ol class="steps">
    <li>Ouvrez votre application d’authentification (TOTP, 6 chiffres, 30 secondes).</li>
    <li>Ajoutez un compte <strong>par saisie manuelle</strong> avec cette clé :
      <p class="secret"><code><?= e($secret) ?></code></p>
      <details><summary>Adresse otpauth (si votre application accepte l’import)</summary><p class="small"><code><?= e($uri) ?></code></p></details>
    </li>
    <li>Saisissez ci-dessous le code affiché par l’application.</li>
  </ol>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/mfa/enrolement">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="code">Code à 6 chiffres</label>
      <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required autofocus>
    </div>
    <button type="submit" class="btn">Activer</button>
  </form>
  <p class="small">La clé ci-dessus n’est affichée que pendant cet enrôlement. Elle est ensuite stockée chiffrée.</p>
</section>
