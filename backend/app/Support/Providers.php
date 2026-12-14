<?php

namespace App\Support;

final class Providers
{
    public const LABELS = [
        'hostinger' => 'Hostinger Email',
        'hostgator' => 'HostGator (cPanel) Email',
        'custom' => 'Custom SMTP / IMAP',
    ];

    public static function presets(): array
    {
        return [
            [
                'provider' => 'hostinger', 'label' => self::LABELS['hostinger'],
                'smtp_hostname' => 'smtp.hostinger.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
                'imap_hostname' => 'imap.hostinger.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
                'note' => 'Common Hostinger defaults. Confirm them in hPanel > Emails > Connect apps and devices.',
            ],
            [
                'provider' => 'hostgator', 'label' => self::LABELS['hostgator'],
                'smtp_hostname' => null, 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
                'imap_hostname' => null, 'imap_port' => 993, 'imap_encryption' => 'ssl',
                'note' => 'HostGator has no single mail hostname. Copy it from cPanel > Email Accounts > Connect Devices.',
            ],
            [
                'provider' => 'custom', 'label' => self::LABELS['custom'],
                'smtp_hostname' => null, 'smtp_port' => 587, 'smtp_encryption' => 'starttls',
                'imap_hostname' => null, 'imap_port' => 993, 'imap_encryption' => 'ssl',
                'note' => 'Enter the settings your mail provider publishes.',
            ],
        ];
    }
}
