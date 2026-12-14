<?php

use App\Models\User;
use App\Support\CredentialCipher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

// Prints a new credential key. It is not written anywhere: put it in .env yourself and back it
// up somewhere safe. Changing it later makes every saved mailbox password unreadable.
Artisan::command('ehm:credential-key', function () {
    $this->line(CredentialCipher::generateKey());
    $this->comment('Set this as EHM_CREDENTIAL_KEY in .env (outside the database) and keep a backup.');
})->purpose('Generate a key for encrypting saved SMTP/IMAP passwords');

// Creates the first super admin. The password is typed at a hidden prompt, never an argument
// (arguments end up in shell history and process lists).
Artisan::command('ehm:create-admin {email} {--name=Administrator}', function (string $email) {
    $email = strtolower(trim($email));
    if (Validator::make(['email' => $email], ['email' => 'required|email:rfc|max:191'])->fails()) {
        $this->error('Enter a valid email address.');

        return 1;
    }
    if (User::where('email', $email)->exists()) {
        $this->error('A user with this email already exists.');

        return 1;
    }
    $password = (string) $this->secret('Password (12+ characters)');
    if (mb_strlen($password) < 12 || $password !== (string) $this->secret('Repeat password')) {
        $this->error('Passwords must match and be at least 12 characters.');

        return 1;
    }
    User::create([
        'full_name' => (string) $this->option('name'),
        'email' => $email,
        'password' => Hash::make($password),
        'is_super_admin' => true,
        'status' => 'active',
    ]);
    $this->info("Super admin {$email} created.");

    return 0;
})->purpose('Create a super admin account');
