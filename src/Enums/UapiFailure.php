<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm\Enums;

/**
 * What kind of refusal a failed UAPI call was.
 *
 * cPanel sends only a sentence, so this is read from its English wording. An
 * account that uses another language, or a new wording, gives Unknown: always
 * keep a branch for it.
 */
enum UapiFailure: string
{
    /** The file, folder, domain, mailbox or other thing the call names isn't there. */
    case Missing = 'missing';

    case AlreadyExists = 'already_exists';

    /** The account's plan has no room for another one. */
    case LimitReached = 'limit_reached';

    /** The feature is switched off in the account's feature list. */
    case FeatureDisabled = 'feature_disabled';

    case Unknown = 'unknown';

    public static function fromMessage(string $message): self
    {
        return match (true) {
            // A module or function this cPanel version doesn't have is not a missing file or domain.
            preg_match('/\b(?:function|module)\b[^.]*\bdoes not exist\b/i', $message) === 1 => self::Unknown,
            preg_match('/\bmaximum (?:number of|allowed)\b|\bexceeded the maximum\b/i', $message) === 1 => self::LimitReached,
            preg_match('/\bdo(?:es)? not have (?:access to )?the feature\b/i', $message) === 1 => self::FeatureDisabled,
            preg_match('/\balready exists?\b/i', $message) === 1 => self::AlreadyExists,
            preg_match('/\bdo(?:es)? not exist\b|\bno such file or directory\b/i', $message) === 1 => self::Missing,
            default => self::Unknown,
        };
    }
}
