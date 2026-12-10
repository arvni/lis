<?php

declare(strict_types=1);

namespace App\Domains\Notification\Enums;

/**
 * Reply codes of the Omantel iSmart SMS gateway (SMSDynamicAPI.aspx answers with the bare number).
 */
enum OmantelSmsResponseCode: int
{
    case SUCCESS = 1;
    case COMPANY_NOT_EXIST = 2;
    case USER_OR_PASSWORD_WRONG = 3;
    case LOW_CREDIT = 4;
    case MESSAGE_BLANK = 5;
    case MESSAGE_LENGTH_EXCEEDED = 6;
    case ACCOUNT_INACTIVE = 7;
    case MOBILE_NO_EMPTY = 8;
    case INVALID_MOBILE_NO = 9;
    case INVALID_LANGUAGE = 10;
    case UNKNOWN_ERROR = 11;
    case ACCOUNT_BLOCKED = 12;
    case ACCOUNT_EXPIRED = 13;
    case CREDIT_EXPIRED = 14;
    case INVALID_HTTP_REQUEST = 15;
    case INVALID_DATETIME = 16;
    case USER_NOT_REGISTERED = 18;
    case IP_BLOCKED = 20;
    case IP_OUTSIDE_OMAN = 21;
    case INVALID_FLASH_PARAM = 22;
    case MOBILE_NUMBER_OPTOUT = 23;

    /** The code in a gateway reply body, or null when the body is not one of the known codes. */
    public static function fromBody(string $body): ?self
    {
        $body = trim($body);

        return ctype_digit($body) ? self::tryFrom((int) $body) : null;
    }

    public function description(): string
    {
        return match ($this) {
            self::SUCCESS => 'Message pushed successfully.',
            self::COMPANY_NOT_EXIST => 'Company does not exist.',
            self::USER_OR_PASSWORD_WRONG => 'User or password is wrong.',
            self::LOW_CREDIT => 'Credit is low.',
            self::MESSAGE_BLANK => 'Message is blank.',
            self::MESSAGE_LENGTH_EXCEEDED => 'Message length exceeded.',
            self::ACCOUNT_INACTIVE => 'Account is inactive.',
            self::MOBILE_NO_EMPTY => 'Mobile number is empty.',
            self::INVALID_MOBILE_NO => 'Invalid mobile number.',
            self::INVALID_LANGUAGE => 'Invalid language.',
            self::UNKNOWN_ERROR => 'Unknown error.',
            self::ACCOUNT_BLOCKED => 'Account blocked by the administrator (repeated failed logins).',
            self::ACCOUNT_EXPIRED => 'Account expired.',
            self::CREDIT_EXPIRED => 'Credit expired.',
            self::INVALID_HTTP_REQUEST => 'Invalid HTTP request or parameters.',
            self::INVALID_DATETIME => 'Invalid date/time parameter.',
            self::USER_NOT_REGISTERED => 'Web service user not registered.',
            self::IP_BLOCKED => 'Client IP address has been blocked.',
            self::IP_OUTSIDE_OMAN => 'Client IP is outside Oman.',
            self::INVALID_FLASH_PARAM => 'Wrong flash message parameter.',
            self::MOBILE_NUMBER_OPTOUT => 'Mobile number opted out by the customer; SMS not sent.',
        };
    }
}
