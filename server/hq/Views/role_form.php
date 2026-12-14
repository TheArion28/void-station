<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $target */
/** @var list<array> $roles */
/** @var string|null $error */
/** @var string $reason */
?>
<h1>Changement de grade</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e($target['username']) ?> (actuellement : <?= e($target['role_name']) ?>)</h2>
  <p>Cette demande sera <strong>soumise à un autre compte autorisé</strong> : vous ne pouvez pas l’approuver vous-même. Elle expire au bout de 24 heures. Le grade ne change qu’à l’approbation.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<?php if ($roles === []): ?>
  <p>Aucun grade n’est attribuable à ce compte avec votre niveau.</p>
<?php else: ?>
  <form method="post" action="/personnel/<?= e((string) $target['id']) ?>/grade">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <div class="field">
      <label for="role_id">Nouveau grade</label>
      <select id="role_id" name="role_id" required>
<?php foreach ($roles as $r): ?>
        <option value="<?= e((string) $r['id']) ?>"><?= e($r['name']) ?></option>
<?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="reason">Motif (5 à 255 caractères)</label>
      <input id="reason" name="reason" type="text" value="<?= e($reason) ?>" maxlength="255" required>
    </div>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Déposer la demande</button>
  </form>
<?php endif; ?>
  <p><a href="/personnel">Annuler</a></p>
</section>
