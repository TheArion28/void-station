<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var list<array> $roles */
/** @var string|null $error */
/** @var array $old */
?>
<h1>Inviter un membre</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t">Nouvelle invitation</h2>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<?php if ($roles === []): ?>
  <p>Votre grade ne vous permet d’inviter personne.</p>
<?php else: ?>
  <form method="post" action="/personnel/inviter">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="username">Identifiant (3 à 40 caractères : lettres, chiffres, _ et -)</label>
      <input id="username" name="username" type="text" value="<?= e($old['username']) ?>" maxlength="40" required>
    </div>
    <div class="field">
      <label for="email">Adresse e-mail</label>
      <input id="email" name="email" type="email" value="<?= e($old['email']) ?>" maxlength="190" required>
    </div>
    <div class="field">
      <label for="role_id">Grade</label>
      <select id="role_id" name="role_id" required>
<?php foreach ($roles as $r): ?>
        <option value="<?= e((string) $r['id']) ?>"<?= (int) $old['role'] === (int) $r['id'] ? ' selected' : '' ?>><?= e($r['name']) ?></option>
<?php endforeach; ?>
      </select>
      <small>Seuls les grades inférieurs au vôtre sont proposés.</small>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Créer l’invitation</button>
  </form>
<?php endif; ?>
  <p><a href="/personnel">Retour au personnel</a></p>
</section>
