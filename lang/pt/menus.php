<?php

// Menus (root docs/30 §4): the catalogue, an event's selection, and the
// messages the portal and the panel show for them.
return [
    'errors' => [
        'menu_locked' => 'O menu já não pode ser alterado: foi aprovado ou o prazo terminou.',
        'menu_incomplete' => 'O menu ainda não está completo.',
        'version_conflict' => 'Alguém alterou este menu depois de o ter aberto. Volte a carregá-lo para ver a versão mais recente.',
    ],
    'validation' => [
        'not_offered' => 'Este menu não está disponível para este evento.',
        'not_adult' => 'Escolha aqui um menu de adulto, não um menu infantil.',
        'not_children' => 'Escolha aqui um menu infantil.',
        'group_not_chosen' => 'Este prato não faz parte dos menus escolhidos.',
        'option_not_in_group' => 'Uma destas opções não está disponível neste prato.',
        'too_many' => 'Escolha no máximo uma opção.|Escolha no máximo :max opções.',
        'too_few' => 'Escolha pelo menos uma opção.|Escolha pelo menos :min opções.',
        'menu_required' => 'Escolha um menu.',
        'chosen_not_offered' => 'Um menu já escolhido para este evento não pode ser retirado da oferta. Altere primeiro a escolha.',
        'not_a_guest_choice' => 'Neste prato os convidados não escolhem uma opção.',
        'dish_not_picked' => 'Esta opção não é uma das escolhidas para este prato.',
        'dishes_shape' => 'Envie cada prato com a opção escolhida, ou null.',
        'unknown_menu' => 'Um destes menus não existe.',
        'not_part_of_menu' => 'Este prato ou opção pertence a outro menu.',
        'unknown_language' => 'O texto só pode ser escrito nos idiomas que o produto suporta. Não suportados: :languages.',
        'name_required' => 'Indique um nome em pelo menos um idioma.',
        'too_many_photos' => 'Uma opção pode ter no máximo :max fotografias.',
        'unknown_photo' => 'Uma destas fotografias não pertence a esta opção.',
    ],
    'notifications' => [
        'submitted_title' => 'Menu enviado para aprovação: :event',
        'submitted_message' => ':client enviou o menu de :event, a :date. Aguarda a sua aprovação.',
    ],
];
