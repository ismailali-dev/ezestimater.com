<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/**
 * Password strength rule that tells the user exactly what is missing,
 * instead of the generic "The password format is invalid." message.
 *
 * Requirements: 8+ characters, a lowercase letter, an uppercase letter,
 * a number and one special character from @ $ ! % * # ? &
 */
class StrongPassword implements Rule
{
    protected $message = 'The password is not strong enough.';

    public function passes($attribute, $value)
    {
        $value = (string) $value;

        if (strlen($value) < 8) {
            $this->message = 'Password must be at least 8 characters long.';
            return false;
        }

        if (!preg_match('/[a-z]/', $value)) {
            $this->message = 'Password must contain at least one lowercase letter (a-z).';
            return false;
        }

        if (!preg_match('/[A-Z]/', $value)) {
            $this->message = 'Password must contain at least one uppercase letter (A-Z).';
            return false;
        }

        if (!preg_match('/[0-9]/', $value)) {
            $this->message = 'Password must contain at least one number (0-9).';
            return false;
        }

        if (!preg_match('/[@$!%*#?&]/', $value)) {
            $this->message = 'Password must contain at least one special character (@ $ ! % * # ? &).';
            return false;
        }

        return true;
    }

    public function message()
    {
        return $this->message;
    }
}
