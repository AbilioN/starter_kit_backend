<?php

declare(strict_types=1);

// Espaços e plantas (docs/28 na raiz).
return [
    'version_conflict' => ':name guardou esta planta depois de a abrir. Recarregue-a para ver as alterações.',
    'not_a_space' => 'Só um espaço tem planta.',
    'copy_of' => 'Cópia de :name',
    'label_required' => 'Dê ao elemento um nome em pelo menos um idioma.',
    'generator' => [
        'too_small' => 'A área é pequena demais para esta disposição.',
        'wrong_type' => 'Escolha um tipo de elemento ativo que tenha lugares: uma fila de cadeiras para filas, uma mesa para banquete.',
    ],
    'document' => [
        'not_object' => 'Tem de ser um objeto.',
        'not_list' => 'Tem de ser uma lista.',
        'too_large' => 'A planta ultrapassa 1 MB.',
        'schema' => 'Versão de formato de planta desconhecida.',
        'unit' => 'As plantas são medidas em centímetros.',
        'bounds' => 'A sala precisa de largura e altura.',
        'too_many_elements' => 'Uma planta tem no máximo :max elementos.',
        'too_many_seats' => 'Uma planta tem no máximo :max lugares.',
        'too_many_element_seats' => 'Um elemento tem no máximo :max lugares.',
        'too_many_icons' => 'Uma planta tem no máximo :max ícones.',
        'too_many_props' => 'Um elemento tem no máximo 20 propriedades.',
        'seat_mode' => 'Os lugares têm de ser um de: :modes.',
        'seat_count' => 'O número de lugares tem de ser um número inteiro de 1 a :max.',
        'key' => 'Use apenas letras minúsculas, algarismos e sublinhados.',
        'icon_path' => 'Um ícone tem de ser um caminho SVG com no máximo 4 KB.',
        'icon_missing' => 'Este ícone não está na planta.',
        'id' => 'Cada elemento precisa de um id com letras, algarismos, "-" ou "_".',
        'duplicate_id' => 'Este id está repetido.',
        'seat_id' => 'O id de um lugar é o id do elemento seguido de ".s" e um número (:element.s1).',
        'kind' => 'Forma desconhecida.',
        'layer' => 'Esta planta só tem estas camadas: :layers.',
        'colour' => 'Use uma cor hexadecimal, como #1F2937.',
        'scalar' => 'Tem de ser texto, número, sim/não ou vazio.',
        'points' => 'São precisos pelo menos :min pontos.',
        'point' => 'Um ponto é um par de números.',
        'leaves' => 'Uma porta tem uma ou duas folhas.',
        'zone' => 'Só um retângulo, um círculo, uma elipse ou um polígono pode ser uma área.',
        'text' => 'Tem de ser texto.',
        'text_length' => 'No máximo :max caracteres.',
        'plain_text' => 'Apenas texto simples, sem caracteres de controlo.',
        'number' => 'Tem de ser um número.',
        'range' => 'Tem de estar entre :min e :max.',
    ],
];
