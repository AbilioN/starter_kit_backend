<?php

declare(strict_types=1);

// Spaces and floor plans (root docs/28).
return [
    'version_conflict' => ':name saved this plan after you opened it. Reload it to see their changes.',
    'not_a_space' => 'Only a space has a floor plan.',
    'copy_of' => 'Copy of :name',
    'label_required' => 'Give the element a name in at least one language.',
    'generator' => [
        'too_small' => 'The area is too small for this arrangement.',
        'wrong_type' => 'Choose an active element type that seats people: a row of seats for rows, a table for a banquet.',
    ],
    'document' => [
        'not_object' => 'Must be an object.',
        'not_list' => 'Must be a list.',
        'too_large' => 'The plan is larger than 1 MB.',
        'schema' => 'Unknown plan format version.',
        'unit' => 'Plans are measured in centimetres.',
        'bounds' => 'The room needs a width and a height.',
        'too_many_elements' => 'A plan holds at most :max elements.',
        'too_many_seats' => 'A plan holds at most :max seats.',
        'too_many_element_seats' => 'An element holds at most :max seats.',
        'too_many_icons' => 'A plan holds at most :max icons.',
        'too_many_props' => 'An element holds at most 20 properties.',
        'seat_mode' => 'Seats must be one of: :modes.',
        'seat_count' => 'The number of seats must be a whole number from 1 to :max.',
        'key' => 'Use lower-case letters, digits and underscores only.',
        'icon_path' => 'An icon must be SVG path data of at most 4 KB.',
        'icon_missing' => 'This icon is not in the plan.',
        'id' => 'Each element needs an id of letters, digits, "-" or "_".',
        'duplicate_id' => 'This id is used twice.',
        'seat_id' => 'A seat id must be the element id followed by ".s" and a number (:element.s1).',
        'kind' => 'Unknown shape.',
        'layer' => 'This plan holds only these layers: :layers.',
        'colour' => 'Use a hex colour such as #1F2937.',
        'scalar' => 'Must be text, a number, yes/no or empty.',
        'points' => 'At least :min points are needed.',
        'point' => 'A point is a pair of numbers.',
        'leaves' => 'A door has one or two leaves.',
        'zone' => 'Only a rectangle, a circle, an ellipse or a polygon can be an area.',
        'text' => 'Must be text.',
        'text_length' => 'At most :max characters.',
        'plain_text' => 'Plain text only, without control characters.',
        'number' => 'Must be a number.',
        'range' => 'Must be between :min and :max.',
    ],
];
