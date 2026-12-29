<?php

/*
 * Les adresses ouvertes sans connexion. Toute autre route de l'application est fermée : App\Http\Middleware\ClosedByDefault
 * demande un compte de l'administration, sauf si la route a déjà son propre contrôle (connexion, jeton, lien signé).
 * Une adresse ne s'ajoute ici qu'avec la raison de son ouverture ; PublicRoutesTest refuse les autres.
 */
return [
    '/' => 'renvoie vers l’administration',
    'up' => 'contrôle de bon fonctionnement du serveur',

    // Se connecter
    'admin/login' => 'connexion',
    'ext/login' => 'connexion',
    'ext/password-reset/request' => 'mot de passe oublié',
    'aide/login' => 'connexion',
    'oauth/token' => 'échange du secret d’une application cliente contre un jeton',
    'oauth/device/code' => 'Passport : demande de code d’un appareil déclaré',
    'sanctum/csrf-cookie' => 'jeton de formulaire, aucune donnée',

    // Livewire : la page de connexion s'en sert ; ses envois et aperçus de fichiers demandent une adresse signée
    'livewire-*' => 'mécanique des écrans',

    // Le contrôle se fait dans le code de la route
    'api/msgraph/*' => 'appels de Microsoft, vérifiés par le secret de l’abonnement',
    'filament/exports/{export}/download' => 'Filament vérifie la connexion et le propriétaire',
    'filament/imports/{import}/failed-rows/download' => 'Filament vérifie la connexion et le propriétaire',
    'storage/{path}' => 'fichiers privés : adresse signée exigée par Laravel',
];
