<?php
declare(strict_types=1);

use App\Security\Csrf;
use Hq\Security\Rbac;

/** @var string $title */
/** @var array|null $staff */
$css = '/assets/hq.css?v=' . substr((string) @md5_file(BASE_PATH . '/public-hq/assets/hq.css'), 0, 8);
$staff = $staff ?? null;
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="color-scheme" content="dark">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="<?= e($css) ?>">
</head>
<body>
<header class="top">
  <span class="brand">VOID STATION <strong>HQ</strong></span>
<?php if ($staff !== null): ?>
  <nav aria-label="Navigation du HQ">
    <a href="/">Accueil</a>
<?php if (Rbac::can('hq.staff.view')): ?>
    <a href="/personnel">Personnel</a>
<?php endif; ?>
<?php if (Rbac::can('hq.economy.view')): ?>
    <a href="/economie">Économie</a>
<?php endif; ?>
<?php if (Rbac::can('hq.station.fault.view')): ?>
    <a href="/pannes">Pannes</a>
<?php endif; ?>
<?php if (Rbac::can('hq.guild.view')): ?>
    <a href="/guildes">Guildes</a>
<?php endif; ?>
<?php if (Rbac::can('hq.settings.view')): ?>
    <a href="/reglages">Réglages</a>
<?php endif; ?>
<?php if (Rbac::can('hq.audit.view')): ?>
    <a href="/journal">Journal</a>
<?php endif; ?>
<?php if (Rbac::can('hq.audit.verify')): ?>
    <a href="/journal/verification">Intégrité</a>
<?php endif; ?>
  </nav>
  <form method="post" action="/deconnexion" class="logout">
    <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
    <span class="who"><?= e($staff['username']) ?> · <?= e($staff['role_name']) ?></span>
    <button type="submit" class="btn small">Se déconnecter</button>
  </form>
<?php endif; ?>
</header>
<main class="page">
<?php $bgBanner = $staff !== null ? \Hq\Security\Breakglass::banner() : null; ?>
<?php if ($bgBanner !== null): ?>
<p class="alert" role="alert"><strong>COMPTE DE SECOURS OUVERT</strong> : fermeture automatique à <?= e($bgBanner['expires_at']) ?> UTC (dans <?= e((string) $bgBanner['remaining_min']) ?> min). Chaque connexion est journalisée et signalée.</p>
<?php endif; ?>
