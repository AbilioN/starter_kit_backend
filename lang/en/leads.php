<?php

// Lead forms on the tenant's own website (root docs/35).
return [
    'defaults' => [
        'title' => 'Ask us for information',
        'intro' => '',
        'submit_label' => 'Send',
        'success_message' => 'Thank you. We have received your request and will get back to you soon.',
        'consent_label' => 'I agree that my details are used to answer this request.',
    ],

    'fields' => [
        'name' => 'Name',
        'email' => 'E-mail',
        'phone' => 'Phone',
        'organization' => 'Company or organisation',
        'message' => 'Message',
        'consent' => 'consent',
    ],

    'page' => [
        'required' => 'required',
        'choose' => 'Choose…',
        'privacy' => 'Privacy policy',
        'errors' => 'Please check the fields marked below.',
        'contact_needed' => 'Give us an e-mail or a phone number so that we can reply.',
        'too_many' => 'Too many requests from this connection. Please try again later.',
        'unavailable_title' => 'This form is not available',
        'unavailable_body' => 'It may have been switched off or replaced. Please contact the business directly.',
        'sent_title' => 'Request sent',
        'frame_title' => 'Contact form',
    ],

    'deal_title' => 'Request from :name',
    'activity_no_message' => 'Sent the form “:form”.',

    'notifications' => [
        'title' => 'New request from “:form”: :name',
        'message' => ':name wrote: “:excerpt”',
        'message_empty' => ':name sent the form.',
        'duplicate_email' => 'Possible duplicate: same e-mail as :other.',
        'duplicate_phone' => 'Possible duplicate: same phone as :other.',
    ],

    'email' => [
        'open' => 'Open in the panel',
        'footer' => 'You receive this because you answer for requests from this form at :company. It can be changed in Settings, under Lead forms.',
    ],

    'errors' => [
        'unknown_field' => 'This field cannot be used on a form.',
        'duplicate_field' => 'This field is on the form twice.',
        'contact_field_needed' => 'A form needs an e-mail or a phone field, or nobody can reply.',
        'pipeline_inactive' => 'This pipeline is retired.',
        'admin_inactive' => 'This person is not active.',
        'no_pipeline' => 'There is no active pipeline to receive requests.',
    ],
];
