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
        'hq.guild.view' => 'Consulter les guildes, leurs membres, leur stock et leur historique',
        'hq.guild.moderate' => 'Renommer, geler ou dégeler une guilde (ressaisie du mot de passe et du code, motif)',
        'hq.settings.view' => 'Consulter les réglages du jeu',
        'hq.settings.request' => 'Demander le changement d’un réglage du jeu (ressaisie, puis approbation par un autre compte)',
        'hq.settings.approve' => 'Approuver ou refuser le changement d’un réglage demandé par un autre compte',
        'hq.guild.dissolve.request' => 'Demander la dissolution d’une guilde (ressaisie, motif, puis approbation par un autre compte)',
        'hq.guild.dissolve.approve' => 'Approuver ou refuser la dissolution d’une guilde demandée par un autre compte',
    ];

    private const GUILD_STATUS = ['active' => 'Active', 'frozen' => 'Gelée', 'dissolving' => 'Dissolution en cours', 'dissolved' => 'Dissoute'];
    /** 0.2-5 : catalogue des emblèmes (mêmes numéros que le front) */
    private const EMBLEM_SYMBOL = [1 => 'Étoile', 2 => 'Anneau', 3 => 'Comète', 4 => 'Engrenage', 5 => 'Bouclier', 6 => 'Flamme',
        7 => 'Cristal', 8 => 'Croissant', 9 => 'Éclair', 10 => 'Œil', 11 => 'Ancre', 12 => 'Atome'];
    private const EMBLEM_COLOR = [1 => 'ambre', 2 => 'cyan', 3 => 'émeraude', 4 => 'rubis', 5 => 'violet', 6 => 'argent', 7 => 'or', 8 => 'azur'];
    private const GUILD_MODE = ['open' => 'Libre', 'invite' => 'Sur invitation', 'request' => 'Sur demande'];
    private const GUILD_ROLE = ['founder' => 'Commandant (fondateur)', 'officer' => 'Capitaine (officier)', 'member' => 'Opérateur (membre)'];
    private const GUILD_EVENT = ['open' => 'En cours', 'succeeded' => 'Réussi', 'failed' => 'Échoué'];
    private const GUILD_UNLOCK = ['emblem_reactor' => 'Emblème « Cœur rallumé »', 'storage_bonus' => 'Stock agrandi'];
    private const GUILD_ACTION = [
        'created' => 'Fondation', 'joined' => 'Entrée', 'left' => 'Départ', 'kicked' => 'Exclusion', 'invited' => 'Invitation',
        'requested' => 'Demande d’entrée', 'accepted' => 'Acceptation', 'declined' => 'Refus', 'cancelled' => 'Annulation',
        'role_changed' => 'Changement de rôle', 'founder_transferred' => 'Transmission du rôle de fondateur', 'mode_changed' => 'Mode d’entrée',
        'dissolved' => 'Dissolution', 'event_opened' => 'Événement ouvert', 'event_succeeded' => 'Événement réussi',
        'event_failed' => 'Événement échoué', 'renamed' => 'Renommée par la modération', 'frozen' => 'Gelée par la modération',
        'unfrozen' => 'Dégelée par la modération', 'founder_succeeded' => 'Succession (fondateur absent)', 'emblem_set' => 'Emblème choisi',
        'dissolving' => 'Dissolution approuvée par la modération',
    ];
    private const TUNABLE = [
        'guild_create_cost' => 'Coût de création d’une guilde (métal)',
        'guild_max_members' => 'Membres au plus par guilde',
        'guild_donation_daily_cap' => 'Dons au plus par joueur et par 24 h (métal)',
        'guild_metal_cap' => 'Capacité du stock d’une guilde (métal)',
        'guild_reactor_base' => 'Réacteur : métal pour un membre actif',
        'guild_reactor_step' => 'Réacteur : métal par membre actif en plus',
        'guild_reactor_days' => 'Réacteur : durée de l’événement (jours)',
        'guild_reactor_min_age_days' => 'Réacteur : âge minimal de la guilde (jours)',
        'guild_reactor_retry_hours' => 'Réacteur : délai avant un nouvel essai (heures)',
        'guild_reactor_storage_bonus' => 'Réacteur : stock ajouté en cas de réussite (métal)',
        'guild_succession_days' => 'Succession : absence du fondateur avant remplacement (jours)',
        'guild_share_min_days' => 'Dissolution : ancienneté minimale pour une part du stock (jours)',
    ];
    private const TUNABLE_STATUS = ['approved' => 'Appliqué', 'rejected' => 'Refusé', 'cancelled' => 'Retiré', 'stale' => 'Périmé (valeur changée entre-temps)'];

    private const PLAYER_STATUS = ['active' => 'actifs', 'pending' => 'en attente', 'suspended' => 'suspendus'];
    private const MAIL_STATUS = ['pending' => 'en attente', 'sending' => 'en cours', 'sent' => 'envoyés', 'failed' => 'en échec'];

    private const LEDGER_REASON = [
        'initial_grant' => 'Métal initial', 'repair_relay' => 'Réparation du relais', 'extraction' => 'Extraction',
        'adjustment' => 'Ajustement du personnel',
        'calibration' => 'Calibration (événement d’instabilité)', 'event_bonus' => 'Prime d’événement d’instabilité',
        'guild_create' => 'Création d’une guilde', 'guild_donation' => 'Don à une guilde',
        'guild_dissolve_share' => 'Part d’une guilde dissoute', 'storage_upgrade' => 'Agrandissement du stock',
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
        'decision_missing' => 'Choisissez « Approuver » ou « Refuser ».',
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
        'guild_invalid' => 'Guilde introuvable ou dissoute.',
        'guild_name_invalid' => 'Nom refusé : 3 à 24 caractères (lettres, chiffres, espaces, apostrophes, traits d’union), pas un nom réservé.',
        'guild_name_taken' => 'Ce nom de guilde est déjà pris.',
        'guild_same_name' => 'La guilde porte déjà ce nom.',
        'guild_already_frozen' => 'La guilde est déjà gelée.',
        'guild_not_frozen' => 'La guilde n’est pas gelée.',
        'setting_invalid' => 'Réglage inconnu.',
        'setting_value_invalid' => 'Valeur invalide : un nombre entier.',
        'setting_out_of_range' => 'Valeur hors des bornes de ce réglage.',
        'setting_same_value' => 'Le réglage a déjà cette valeur.',
        'setting_pending' => 'Une demande est déjà en attente pour ce réglage.',
        'setting_stale' => 'Le réglage a changé depuis la demande : rien n’a été écrit, la demande est périmée.',
        'dissolve_pending' => 'Une dissolution est déjà demandée pour cette guilde.',
        'dissolve_stale' => 'La guilde a été dissoute entre-temps : rien n’a été écrit, la demande est périmée.',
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

    public static function guildStatus(string $s): string
    {
        return self::GUILD_STATUS[$s] ?? $s;
    }

    public static function guildMode(string $s): string
    {
        return self::GUILD_MODE[$s] ?? $s;
    }

    public static function guildRole(string $s): string
    {
        return self::GUILD_ROLE[$s] ?? $s;
    }

    public static function guildEvent(string $s): string
    {
        return self::GUILD_EVENT[$s] ?? $s;
    }

    public static function guildUnlock(string $s): string
    {
        return self::GUILD_UNLOCK[$s] ?? $s;
    }

    public static function guildAction(string $s): string
    {
        return self::GUILD_ACTION[$s] ?? $s;
    }

    public static function tunable(string $s): string
    {
        return self::TUNABLE[$s] ?? $s;
    }

    public static function tunableStatus(string $s): string
    {
        return self::TUNABLE_STATUS[$s] ?? $s;
    }

    /** 0.2-5 : emblème lisible (« Comète émeraude ») ou « — » */
    public static function emblem(mixed $symbol, mixed $color): string
    {
        if ($symbol === null || $color === null) {
            return '—';
        }
        return (self::EMBLEM_SYMBOL[(int) $symbol] ?? '?') . ' ' . (self::EMBLEM_COLOR[(int) $color] ?? '?');
    }
}
