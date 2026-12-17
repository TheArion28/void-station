-- Droits de l'evenement d'instabilite (migration 015_instability). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/015_instability.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git).
--
-- Tout est ecrit par le JEU. Le HQ n'a AUCUN droit sur station_events : il ne declenche ni ne resout un evenement.
-- station_events : lecture et ajout. Seules les colonnes qui evoluent apres l'ouverture sont modifiables : jamais la cible (target),
--                  le joueur, les dates d'ouverture et d'expiration, l'origine ni le type. Aucune suppression (historique conserve ;
--                  les lignes partent avec leur joueur, par la cle etrangere).
-- Retour arriere (AVANT le DOWN de la migration) : grants/015_instability_revoke.sql, par apply-grants.sh.

GRANT SELECT, INSERT, UPDATE (status, is_open, closed_at, outcome, attempts, try1, try2, try3, effect, effect_applied_at)
  ON voidstation.station_events TO 'void_app'@'@WEB_VM1@';

GRANT SELECT, INSERT, UPDATE (status, is_open, closed_at, outcome, attempts, try1, try2, try3, effect, effect_applied_at)
  ON voidstation.station_events TO 'void_app'@'@WEB_VM2@';
