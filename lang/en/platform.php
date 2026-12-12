<?php

declare(strict_types=1);

// The customer platform and the portal (root docs/29).
return [
    'errors' => [
        'missing_token' => 'This request carries no token.',
        'invalid_token' => 'The token is not valid.',
        'token_expired' => 'The token has expired.',
        'wrong_tenant' => 'The token was issued for another business.',
        'replayed' => 'This token has already been used.',
        'body_mismatch' => 'The request body does not match its signature.',
        'subject_required' => 'This call must be made on behalf of a person.',
        'jwks_unavailable' => 'The platform\'s keys cannot be fetched right now. Try again in a moment.',
        'not_a_client' => 'You do not have access to this business\'s portal.',
        'idempotency_key_required' => 'An Idempotency-Key header is required.',
        'contact_linked' => 'This contact is already linked to another account.',
        'account_linked' => 'This account is already linked to another contact.',
        'invitation_not_found' => 'This invitation was not sent to this contact.',
        'no_pipeline' => 'This business has no active pipeline to receive the message.',
        'not_listed' => 'This business is not listed.',
        'not_adaptable' => 'The furniture of this space cannot be rearranged from the portal.',
        'module_off' => 'This function is not available for this event.',
        'not_found' => 'Not found.',
        'method_not_allowed' => 'This method is not allowed here.',
        'too_many_requests' => 'Too many requests. Try again in a minute.',
        'http_error' => 'The request could not be handled.',
    ],

    'inquiry_deal_title' => 'Inquiry from :name',

    'notifications' => [
        'inquiry_title' => 'New inquiry from :name',
        'inquiry_message' => ':name wrote through the platform: “:excerpt”',
    ],

    'invite' => [
        'no_email' => 'Add an e-mail address before inviting this contact.',
        'already_linked' => 'This contact already has a platform account.',
    ],

    'end' => [
        'not_a_client' => 'This contact does not have portal access.',
    ],

    'portal' => [
        'sections' => [
            'events' => 'Your events',
        ],
    ],
];
