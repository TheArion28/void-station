<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var string|null $error */
?>
<section class="card narrow" aria-labelledby="t">
  <h1 id="t">Rejoindre le HQ</h1>
  <p>Saisissez le code d’invitation que vous a transmis votre administrateur.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/invitation" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="code">Code d’invitation</label>
      <input id="code" name="code" type="text" autocomplete="off" maxlength="60" required autofocus>
      <small>Huit groupes de quatre caractères. Les tirets et les espaces sont acceptés.</small>
    </div>
    <button type="submit" class="btn">Continuer</button>
  </form>
  <p><a href="/connexion">Retour à la connexion</a></p>
</section>
