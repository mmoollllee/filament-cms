<?php

namespace Mmoollllee\Cms\Support;

use Illuminate\Support\HtmlString;
use Mmoollllee\Cms\CmsServiceProvider;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;

/**
 * Spam-protected contact-link shortcodes — [contact_email_link] / [contact_phone_link]
 * plus their RichEditor merge-tag values.
 *
 * Links the current tenant's resolved contact settings and has {@see SpamprotectHtml}
 * protect the link, as it does every mailto:/tel: link an editor sets. Not through
 * laravel-spamprotect's <x-encrypt-email> / <x-encrypt-phone>: their view breaks the
 * line around the address, and in a sentence that shows as a blank before the full
 * stop. Registered automatically by {@see CmsServiceProvider}.
 */
class ContactLinkShortcodes
{
    public static function register(): void
    {
        Shortcodes::register('contact_email_link', fn (array $attrs): string => (string) static::encryptedContactLink('email', $attrs));
        Shortcodes::register('contact_phone_link', fn (array $attrs): string => (string) static::encryptedContactLink('phone', $attrs));
        Shortcodes::registerMergeTagValue('contact_email_link', fn (): HtmlString => static::encryptedContactLink('email'));
        Shortcodes::registerMergeTagValue('contact_phone_link', fn (): HtmlString => static::encryptedContactLink('phone'));
    }

    /**
     * @param  array<string, string>  $attrs  escaped, as {@see Shortcodes} hands them to a handler
     */
    protected static function encryptedContactLink(string $type, array $attrs = []): HtmlString
    {
        $settingKey = $type === 'email' ? 'contact_email' : 'contact_phone';
        $value = app(CurrentTenant::class)->get()?->resolvedSiteSetting($settingKey) ?? '';

        if (blank($value)) {
            return new HtmlString('');
        }

        $scheme = $type === 'email' ? 'mailto' : 'tel';
        $class = filled($attrs['class'] ?? null) ? ' class="'.$attrs['class'].'"' : '';

        return new HtmlString(SpamprotectHtml::protectEmails(
            '<a href="'.$scheme.':'.e($value).'"'.$class.'>'.e($value).'</a>',
        ));
    }
}
