<?php
declare(strict_types=1);

/** Champs de ressaisie (classes B et C) : mot de passe ET code, toujours demandés ensemble. */
?>
    <fieldset class="stepup">
      <legend>Confirmation de sécurité</legend>
      <p class="small">Cette action est sensible : ressaisissez votre mot de passe et un code de votre application (ou un code de secours).</p>
      <div class="field">
        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
      </div>
      <div class="field">
        <label for="code">Code à 6 chiffres, ou code de secours</label>
        <input id="code" name="code" type="text" autocomplete="one-time-code" maxlength="40" required>
      </div>
    </fieldset>
