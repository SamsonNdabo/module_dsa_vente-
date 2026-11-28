<?php

/*
 * Workflow des commandes DSA. Chaque OCCURRENCE (une seule pour une commande simple, N pour une commande récurrente)
 * parcourt ces statuts ; la commande reprend le statut de son occurrence en cours.
 */
return [

    // Transitions autorisées (liste fermée).
    'transitions' => [
        'PLANIFIEE' => ['EN_ATTENTE_PAIEMENT', 'ANNULEE'],     // occurrence future, pas encore active
        'EN_ATTENTE_PAIEMENT' => ['ASSIGNEE', 'ANNULEE'],      // paiement confirmé => stock réservé, succursale déjà fixée
        'ASSIGNEE' => ['EN_PREPARATION', 'ANNULEE'],           // l'agent choisit les IMEI et prépare
        'EN_PREPARATION' => ['PRETE', 'ANNULEE'],
        'PRETE' => ['EN_LIVRAISON', 'LIVREE', 'ANNULEE'],      // LIVREE direct = retrait en magasin (remise au client)
        'EN_LIVRAISON' => ['LIVREE'],                          // stock déjà sorti : plus d'annulation
        'LIVREE' => [],
        'ANNULEE' => [],
    ],

    'terminaux' => ['LIVREE', 'ANNULEE'],

    // Statut logistique associé à chaque statut (mêmes valeurs que CommandeClient::STATUTS_LOGISTIQUE).
    'statut_logistique' => [
        'PLANIFIEE' => 'EN_ATTENTE',
        'EN_ATTENTE_PAIEMENT' => 'EN_ATTENTE',
        'ASSIGNEE' => 'ASSIGNEE',
        'EN_PREPARATION' => 'PREPARATION',
        'PRETE' => 'PRETE',
        'EN_LIVRAISON' => 'EXPEDIEE',
        'LIVREE' => 'LIVREE',
        'ANNULEE' => 'EN_ATTENTE',
    ],

    // Le paiement d'une occurrence (donc la réservation du stock) s'ouvre N jours avant sa date prévue. 0 = toujours ouvert.
    'fenetre_paiement_jours' => 7,

    // Garde-fou : nombre maximum d'occurrences générées pour une commande récurrente.
    'occurrences_max' => 366,

    // Reconnaissance du type de récurrence saisi (recurrence_type) : mots-clés par unité.
    'unites_recurrence' => [
        'jour' => ['JOUR', 'QUOTID', 'DAY', 'DAILY'],
        'semaine' => ['SEM', 'HEBDO', 'WEEK'],
        'mois' => ['MOIS', 'MENSU', 'MONTH'],
        'an' => ['ANNU', 'ANNEE', 'YEAR'],
    ],
];