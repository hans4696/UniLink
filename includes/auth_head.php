<?php
declare(strict_types=1);

/**
 * Shared <head> fragment for UniLink authentication and dashboard pages.
 * Expects $pageTitle (string) to be defined before inclusion.
 */
$title = isset($pageTitle) ? e((string) $pageTitle) . ' — UniLink' : 'UniLink · FCSIT UM';
$csrfToken = get_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title><?= $title ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Google+Sans:ital,wght@0,400..700;1,400..700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/auth.css">
</head>
