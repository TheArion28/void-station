<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var array $q */
/** @var string|null $error */
?>
<h1>Décision sur un réglage</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t"><?= e(Labels::tunable((string) $q['name'])) ?> : <?= e((string) $q['old_value']) ?> → <?= e((string) $q['new_value']) ?></h2>
  <dl>
    <dt>Valeur actuelle</dt><dd><?= e((string) $q['current_value']) ?> (bornes <?= e((string) $q['min_value']) ?> à <?= e((string) $q['max_value']) ?>)</dd>
    <dt>Demandée par</dt><dd><?= e($q['requester']) ?></dd>
    <dt>Motif</dt><dd><?= e($q['reason']) ?></dd>
    <dt>Expire (UTC)</dt><dd><?= e(substr((string) $q['expires_at'], 0, 16)) ?></dd>
  </dl>
<?php if ((int) $q['current_value'] !== (int) $q['old_value']): ?>
  <p class="alert warn" role="status">Le réglage a changé depuis la demande : l’approuver ne changera rien (la demande sera périmée).</p>
<?php endif; ?>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/reglages/demande/<?= e((string) $q['id']) ?>/decision">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <fieldset class="stepup">
      <legend>Votre décision</legend>
      <div class="field">
        <label><input type="radio" name="decision" value="approve" required> Approuver (le réglage change tout de suite)</label>
        <label><input type="radio" name="decision" value="reject"> Refuser</label>
      </div>
    </fieldset>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Valider ma décision</button>
  </form>
  <p><a href="/reglages">Annuler</a></p>
</section>
