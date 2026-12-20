<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Labels;

/** @var array $q */
/** @var string|null $error */
?>
<h1>Décision sur une dissolution</h1>
<section class="card narrow" aria-labelledby="t">
  <h2 id="t">Dissoudre la guilde « <?= e($q['name']) ?> »</h2>
  <dl>
    <dt>État</dt><dd><?= e(Labels::guildStatus((string) $q['status'])) ?></dd>
    <dt>Membres</dt><dd><?= e((string) $q['members']) ?></dd>
    <dt>Stock</dt><dd><?= e((string) $q['metal']) ?> métal</dd>
    <dt>Demandée par</dt><dd><?= e($q['requester']) ?></dd>
    <dt>Motif</dt><dd><?= e($q['reason']) ?></dd>
    <dt>Expire (UTC)</dt><dd><?= e(substr((string) $q['expires_at'], 0, 16)) ?></dd>
  </dl>
<?php if ($q['status'] === 'frozen'): ?>
  <p class="alert warn" role="status">Guilde gelée : si vous approuvez, son stock est perdu, rien n’est partagé.</p>
<?php elseif ($q['status'] !== 'active'): ?>
  <p class="alert warn" role="status">La guilde n’est plus active : l’approuver ne changera rien (la demande sera périmée).</p>
<?php endif; ?>
<?php if ($error !== null): ?>
  <p class="alert" role="alert"><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="/dissolutions/<?= e((string) $q['id']) ?>/decision">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <fieldset class="stepup">
      <legend>Votre décision</legend>
      <div class="field">
        <label><input type="radio" name="decision" value="approve" required> Approuver (la guilde est dissoute dans la minute)</label>
        <label><input type="radio" name="decision" value="reject"> Refuser</label>
      </div>
    </fieldset>
<?php require BASE_PATH . '/hq/Views/_stepup.php'; ?>
    <button type="submit" class="btn">Valider ma décision</button>
  </form>
  <p><a href="/guildes/<?= e((string) $q['guild_id']) ?>">Annuler</a></p>
</section>
