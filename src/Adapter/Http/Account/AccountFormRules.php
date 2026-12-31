<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

/**
 * Class AccountFormRules
 *
 * Public field declarations shared by account forms.
 */
final class AccountFormRules
{
    public const int EMAIL_LIMIT = 254;
    public const array EMAIL = [
        'field'  => 'email',
        'label'  => 'email',
        'rules'  => 'required|type[string]|min_length[1]|max_length['.self::EMAIL_LIMIT.']',
        'errors' => [
            'required'   => 'Enter your email.',
            'type'       => 'Enter text.',
            'min_length' => 'Enter your email.',
            'max_length' => 'Enter no more than '.self::EMAIL_LIMIT.' characters.'
        ]
    ];
    public const array REPLACEMENT = [
        [
            'field'  => 'password',
            'label'  => 'password',
            'rules'  => 'required|type[string]|min_length[8]|max_length[128]',
            'errors' => [
                'required'   => 'Enter your password.',
                'type'       => 'Enter text.',
                'min_length' => 'Enter at least 8 characters.',
                'max_length' => 'Enter no more than 128 characters.'
            ]
        ],
        [
            'field'  => 'password_confirmation',
            'label'  => 'passwordConfirmation',
            'rules'  => 'required|type[string]|min_length[8]|max_length[128]|same[password]',
            'errors' => [
                'required'   => 'Enter your passwordConfirmation.',
                'type'       => 'Enter text.',
                'min_length' => 'Enter at least 8 characters.',
                'max_length' => 'Enter no more than 128 characters.',
                'same'       => 'The passwords must match.'
            ]
        ]
    ];
}
