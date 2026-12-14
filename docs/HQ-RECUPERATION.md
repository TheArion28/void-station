# HQ - Recuperation d'un acces perdu (SSH uniquement, jamais par une porte derobee web)

A utiliser si le fondateur a perdu son appareil TOTP ET ses codes de secours. Procedure PROVISOIRE (etape 10A) :
elle passe par un acces SQL direct et n'inscrit PAS d'entree dans le journal d'audit (le compte de migration n'a pas la cle
de signature). Notez date, motif et auteur dans docs/JOURNAL.md. Une procedure signee et approuvee est dans le "reste a traiter" (B13).

Sur web-vm-01, en root (remplacez PSEUDO) :

    M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
    $M -e "SELECT id, username, status FROM hq_staff WHERE username = 'PSEUDO';"
    # Puis, avec l'id releve :
    $M -e "DELETE FROM hq_mfa_totp WHERE staff_id = ID; DELETE FROM hq_mfa_backup_codes WHERE staff_id = ID;
           UPDATE hq_staff SET status = 'pending_mfa', sess_version = sess_version + 1 WHERE id = ID;"

Le compte revient a l'etat "enrolement du 2FA" : mot de passe seul, puis nouveau secret et nouveaux codes de secours.
Les sessions existantes sont invalidees (sess_version). Si le mot de passe est aussi perdu, remplacez password_hash avec
un hash Argon2id genere par : P='nouveau-mot-de-passe-long' php -r 'echo password_hash(getenv("P"), PASSWORD_ARGON2ID);'
