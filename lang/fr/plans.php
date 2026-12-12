<?php

declare(strict_types=1);

// Espaces et plans de salle (docs/28 à la racine).
return [
    'version_conflict' => ':name a enregistré ce plan après que vous l’avez ouvert. Rechargez-le pour voir ses modifications.',
    'not_a_space' => 'Seul un espace a un plan.',
    'copy_of' => 'Copie de :name',
    'label_required' => 'Donnez à l’élément un nom dans au moins une langue.',
    'generator' => [
        'too_small' => 'La zone est trop petite pour cette disposition.',
        'wrong_type' => 'Choisissez un type d’élément actif qui a des places : une rangée de sièges pour des rangées, une table pour un banquet.',
    ],
    'document' => [
        'not_object' => 'Doit être un objet.',
        'not_list' => 'Doit être une liste.',
        'too_large' => 'Le plan dépasse 1 Mo.',
        'schema' => 'Version de format de plan inconnue.',
        'unit' => 'Les plans se mesurent en centimètres.',
        'bounds' => 'La salle a besoin d’une largeur et d’une hauteur.',
        'too_many_elements' => 'Un plan contient au plus :max éléments.',
        'too_many_seats' => 'Un plan contient au plus :max places.',
        'too_many_element_seats' => 'Un élément contient au plus :max places.',
        'too_many_icons' => 'Un plan contient au plus :max icônes.',
        'too_many_props' => 'Un élément contient au plus 20 propriétés.',
        'seat_mode' => 'Les places doivent être l’une de : :modes.',
        'seat_count' => 'Le nombre de places doit être un nombre entier de 1 à :max.',
        'key' => 'Utilisez uniquement des minuscules, des chiffres et des tirets bas.',
        'icon_path' => 'Une icône doit être un tracé SVG d’au plus 4 Ko.',
        'icon_missing' => 'Cette icône n’est pas dans le plan.',
        'id' => 'Chaque élément a besoin d’un id fait de lettres, de chiffres, de « - » ou de « _ ».',
        'duplicate_id' => 'Cet id est utilisé deux fois.',
        'seat_id' => 'L’id d’une place est l’id de l’élément suivi de « .s » et d’un nombre (:element.s1).',
        'kind' => 'Forme inconnue.',
        'layer' => 'Ce plan n’accepte que ces calques : :layers.',
        'colour' => 'Utilisez une couleur hexadécimale, comme #1F2937.',
        'scalar' => 'Doit être un texte, un nombre, oui/non ou vide.',
        'points' => 'Il faut au moins :min points.',
        'point' => 'Un point est une paire de nombres.',
        'leaves' => 'Une porte a un ou deux battants.',
        'zone' => 'Seul un rectangle, un cercle, une ellipse ou un polygone peut être une zone.',
        'text' => 'Doit être un texte.',
        'text_length' => 'Au plus :max caractères.',
        'plain_text' => 'Texte simple uniquement, sans caractères de contrôle.',
        'number' => 'Doit être un nombre.',
        'range' => 'Doit être compris entre :min et :max.',
    ],
];
