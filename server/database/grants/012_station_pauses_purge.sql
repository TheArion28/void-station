-- Droits de la purge des periodes de veille (012, DEC-096). Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/012_station_pauses_purge.sql
-- Le JEU (cron) peut supprimer les periodes de veille que le calcul ne lira plus jamais (App\Game\PausePurge).
-- Les autres droits de 011 sont inchanges : le debut d'une periode et son joueur restent non modifiables. Le HQ n'a toujours aucun droit.
-- Retour arriere : REVOKE DELETE ON voidstation.station_pauses FROM 'void_app'@'192.0.2.10'; (idem .202)

GRANT DELETE ON voidstation.station_pauses TO 'void_app'@'192.0.2.10';
GRANT DELETE ON voidstation.station_pauses TO 'void_app'@'192.0.2.10';
