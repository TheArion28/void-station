<?php
declare(strict_types=1);

use App\Security\Csrf;

/** @var array $x */
/** @var string|null $error */
?>
<h1>Décision sur une réinitialisation</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t">Réinitialiser <?= e($x['target_name']) ?> (<?= e($x['role_name']) ?>)</h2>
  <dl>
    <dt>Demandé par</dt><dd><?= e($x['requested_by_name']) ?></dd>
    <dt>Motif</dt><dd><?= e($x['reason']) ?></dd>
    <dt>Expire (UTC)</dt><dd><?= e(substr((string) $x['expires_at'], 0, 16)) ?></dd>
  </dl>
  <p class="alert warn" role="status">Vérifiez l’identité de la personne par un autre canal avant d’approuver. Le code affiché ensuite donne accès au compte.</p>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/personnel/reinitialisation/<?= e((string) $x['id']) ?>/decision">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <fieldset class="stepup">
      <legend>Votre décision</legend>
      <div class="field">
        <label><input type="radio" name="decision" value="approve" required> Approuver (mot de passe et second facteur invalidés, sessions fermées)</label>
        <label><input type="radio" name="decision" value="reject"> Refuser</label>
      </div>
    </fieldset>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Valider ma décision</button>
  </form>
  <p><a href="/personnel">Annuler</a></p>
</section>
