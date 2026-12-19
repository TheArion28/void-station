<?php
declare(strict_types=1);

namespace Hq;

use App\Game\AdjustmentRules;

/** Libellés français affichés dans le HQ. Aucun code technique n'est montré tel quel à l'écran. */
final class Labels
{
    private const STATUS = [
        'active' => 'Actif', 'pending_mfa' => 'En attente du second facteur', 'invited' => 'Invité', 'disabled' => 'Désactivé',
        'pending' => 'En attente', 'approved' => 'Approuvé', 'rejected' => 'Refusé', 'cancelled' => 'Retiré',
        'expired' => 'Expiré', 'applied' => 'Appliqué', 'failed' => 'Échec', 'suspended' => 'Suspendu', 'done' => 'Terminée',
    ];

    private const EVENTS = [
        'csrf_fail' => 'Jeton CSRF invalide', 'ratelimit' => 'Limite de débit atteinte', 'login_fail' => 'Échec de connexion',
        '2fa_fail' => 'Échec du second facteur', 'forbidden' => 'Accès refusé', 'scan_path' => 'Chemin suspect',
    ];

    /** Descriptions affichées (la base les stocke en ASCII sans accents : on les rétablit ici). */
    private const PERMISSIONS = [
        'hq.dashboard.view' => 'Voir le tableau de bord',
        'hq.audit.view' => 'Consulter le journal d’audit (la consultation est journalisée)',
        'hq.audit.verify' => 'Vérifier l’intégrité du journal d’audit',
        'hq.staff.view' => 'Voir la liste du personnel et les demandes en cours',
        'hq.staff.invite' => 'Inviter un nouveau membre du personnel (ressaisie du mot de passe et du code)',
        'hq.staff.disable' => 'Désactiver un compte du personnel (ressaisie du mot de passe et du code)',
        'hq.staff.role.request' => 'Demander un changement de grade (ressaisie, puis approbation par un autre compte)',
        'hq.staff.role.approve' => 'Approuver ou refuser un changement de grade demandé par un autre compte',
        'hq.economy.view' => 'Consulter les joueurs, leur registre de métal et les ajustements',
        'hq.economy.adjust.request' => 'Demander un ajustement de métal (ressaisie, puis approbation par un autre compte)',
        'hq.economy.adjust.approve' => 'Approuver ou refuser un ajustement de métal demandé par un autre compte',
        'hq.staff.reset.request' => 'Demander la réinitialisation d’un membre (ressaisie, puis approbation par un autre compte)',
        'hq.staff.reset.approve' => 'Approuver ou refuser une réinitialisation demandée par un autre compte',
        'hq.station.fault.view' => 'Consulter les pannes de réacteur',
        'hq.station.fault.request' => 'Demander une panne de réacteur (ressaisie, puis approbation par un autre compte)',
        'hq.station.fault.approve' => 'Approuver ou refuser une panne de réacteur demandée par un autre compte',
    ];

    private const PLAYER_STATUS = ['active' => 'actifs', 'pending' => 'en attente', 'suspended' => 'suspendus'];
    private const MAIL_STATUS = ['pending' => 'en attente', 'sending' => 'en cours', 'sent' => 'envoyés', 'failed' => 'en échec'];

    private const LEDGER_REASON = [
        'initial_grant' => 'Métal initial', 'repair_relay' => 'Réparation du relais', 'extraction' => 'Extraction',
        'adjustment' => 'Ajustement du personnel',
        'calibration' => 'Calibration (événement d’instabilité)', 'event_bonus' => 'Prime d’événement d’instabilité',
        'guild_create' => 'Création d’une guilde', 'guild_donation' => 'Don à une guilde',
    ];
    private const ACTOR = ['system' => 'Système', 'player' => 'Joueur', 'staff' => 'Personnel'];
    private const RECON = ['ok' => 'Conforme', 'anomalies' => 'Anomalies', 'error' => 'Erreur'];

    /** Motifs d'un ajustement ou d'une panne refusé par le jeu à l'application (il revérifie tout). */
    private const APPLY_RESULT = [
        'insufficient_funds' => 'Solde insuffisant', 'over_capacity' => 'Dépasse la capacité de stockage',
        'no_wallet' => 'Joueur sans portefeuille', 'same_person' => 'Demandeur et approbateur identiques',
        'amount' => 'Montant hors limites', 'stale' => 'Approbation périmée', 'player_inactive' => 'Joueur inactif',
        'daily_cap' => 'Plafond quotidien atteint', 'idempotency_conflict' => 'Conflit d’idempotence',
        'duration' => 'Durée hors limites', 'cap' => 'Trop de pannes simultanées',
    ];

    private const ERRORS = [
        'username_invalid' => 'Identifiant invalide (3 à 40 caractères : lettres, chiffres, _ et -).',
        'email_invalid' => 'Adresse e-mail invalide.',
        'role_invalid' => 'Ce grade n’est pas attribuable avec votre niveau.',
        'taken' => 'Cet identifiant ou cette adresse existe déjà.',
        'invitation_pending' => 'Une invitation est déjà en cours pour cet identifiant ou cette adresse.',
        'invitation_invalid' => 'Invitation invalide, expirée ou déjà utilisée.',
        'stepup_failed' => 'Mot de passe ou code incorrect.',
        'stepup_locked' => 'Trop de tentatives. Réessayez dans quelques minutes.',
        'target_invalid' => 'Compte introuvable ou inactif.',
        'self_forbidden' => 'Vous ne pouvez pas agir sur votre propre compte.',
        'rank_forbidden' => 'Votre grade ne permet pas cette action sur ce compte.',
        'already_disabled' => 'Ce compte est déjà désactivé.',
        'same_role' => 'Le compte a déjà ce grade.',
        'request_pending' => 'Une demande de changement de grade est déjà en attente pour ce compte.',
        'reason_invalid' => 'Indiquez un motif d’au moins 5 caractères.',
        'request_invalid' => 'Demande introuvable, déjà traitée ou non modifiable par vous.',
        'expired' => 'La demande a expiré.',
        'same_person' => 'La demande doit être traitée par un autre compte que celui qui l’a déposée.',
        'requester_inactive' => 'Le demandeur n’est plus actif : la demande ne peut pas être approuvée.',
        'target_inactive' => 'Le compte visé n’est plus actif.',
        'stale' => 'Le grade du compte a changé depuis la demande : elle est périmée.',
        'password_short' => 'Mot de passe : 16 caractères minimum.',
        'password_long' => 'Mot de passe : 128 caractères maximum.',
        'password_chars' => 'Le mot de passe contient des caractères non autorisés.',
        'password_contains_identity' => 'Le mot de passe ne doit pas contenir l’identifiant ni le début de l’adresse e-mail.',
        'password_weak' => 'Mot de passe trop peu varié.',
        'password_mismatch' => 'Les deux mots de passe ne correspondent pas.',
        'invalid_code' => 'Code invalide ou expiré.',
        'player_invalid' => 'Joueur introuvable ou inactif.',
        'adjust_open' => 'Un ajustement est déjà en cours pour ce joueur : attendez qu’il soit traité.',
        'busy' => 'Une autre opération est en cours pour ce joueur. Réessayez dans un instant.',
        'duration_invalid' => 'Durée invalide : un multiple de 10 minutes, de 10 à 180.',
        'reset_pending' => 'Une réinitialisation est déjà en attente pour ce compte.',
        'reset_invalid' => 'Réinitialisation invalide, expirée ou déjà utilisée.',
        'fault_open' => 'Une panne est déjà en cours ou demandée pour ce joueur : attendez qu’elle soit terminée.',
        'bg_protected' => 'Le compte de secours ne se gère que par la commande SSH sur le serveur.',
    ];

    private const BG_STATE = ['sealed' => 'Scellé (prêt à servir)', 'open' => 'OUVERT', 'used' => 'Consommé : rotation nécessaire'];
    private const BG_CAUSE = ['manual' => 'commande SSH', 'expired' => 'délai écoulé'];
    private const BG_ANOMALY = [
        'seal_mac' => 'modification de la base hors procédure', 'role_changed' => 'grade modifié',
        'staff_not_active' => 'compte inactif pendant la fenêtre', 'staff_active_unexpected' => 'compte actif hors fenêtre',
        'totp_present' => 'un second facteur TOTP a été ajouté',
    ];
    private const ALERT_LEVEL = ['critical' => 'Critique', 'warning' => 'Attention', 'info' => 'Information'];
    private const ALERT_KIND = [
        'bg_create' => 'Compte de secours créé', 'bg_rotate' => 'Compte de secours re-scellé', 'bg_open' => 'Compte de secours ouvert',
        'bg_login' => 'Connexion au compte de secours', 'bg_close' => 'Compte de secours refermé',
        'bg_seal_invalid' => 'Scellé du compte de secours altéré',
    ];
    private const ALERT_MAIL = ['pending' => 'en attente', 'queued' => 'mis en file', 'skipped' => 'aucun destinataire'];

    public static function status(string $status): string
    {
        return self::STATUS[$status] ?? $status;
    }

    public static function event(string $type): string
    {
        return self::EVENTS[$type] ?? $type;
    }

    public static function permission(string $slug, string $fallback): string
    {
        return self::PERMISSIONS[$slug] ?? $fallback;
    }

    public static function playerStatus(string $status): string
    {
        return self::PLAYER_STATUS[$status] ?? $status;
    }

    public static function mailStatus(string $status): string
    {
        return self::MAIL_STATUS[$status] ?? $status;
    }

    public static function ledgerReason(string $reason): string
    {
        return self::LEDGER_REASON[$reason] ?? $reason;
    }

    public static function actor(string $actor): string
    {
        return self::ACTOR[$actor] ?? $actor;
    }

    public static function recon(string $status): string
    {
        return self::RECON[$status] ?? $status;
    }

    public static function applyResult(?string $code): string
    {
        return $code === null || $code === '' ? '' : (self::APPLY_RESULT[$code] ?? 'Refusé par le jeu');
    }

    public static function breakglassState(string $state): string
    {
        return self::BG_STATE[$state] ?? $state;
    }

    public static function breakglassCause(string $cause): string
    {
        return self::BG_CAUSE[$cause] ?? $cause;
    }

    public static function breakglassAnomaly(string $code): string
    {
        return self::BG_ANOMALY[$code] ?? $code;
    }

    public static function alertLevel(string $level): string
    {
        return self::ALERT_LEVEL[$level] ?? $level;
    }

    public static function alertKind(string $kind): string
    {
        return self::ALERT_KIND[$kind] ?? $kind;
    }

    public static function alertMail(string $state): string
    {
        return self::ALERT_MAIL[$state] ?? $state;
    }

    public static function error(string $code): string
    {
        if ($code === 'delta_invalid') {
            return 'Montant invalide : un entier non nul, ' . AdjustmentRules::MAX . ' au maximum en valeur absolue.';
        }
        return self::ERRORS[$code] ?? 'Action refusée.';
    }
}
