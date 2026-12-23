<?php

namespace App\Support;

use Spatie\Csp\Directive;
use Spatie\Csp\Keyword;
use Spatie\Csp\Policy;
use Spatie\Csp\Preset;
use Spatie\Csp\Scheme;

class ContentSecurityPolicy implements Preset
{
    private const string BUNNY_FONTS = 'https://fonts.bunny.net';

    public function configure(Policy $policy): void
    {
        $policy
            ->add(Directive::BASE, Keyword::SELF)
            ->add(Directive::CONNECT, Keyword::SELF)
            ->add(Directive::DEFAULT, Keyword::SELF)
            ->add(Directive::FONT, Keyword::SELF)
            ->add(Directive::FORM_ACTION, Keyword::SELF)
            ->add(Directive::FRAME_ANCESTORS, Keyword::NONE)
            ->add(Directive::IMG, [Keyword::SELF, Scheme::DATA])
            ->add(Directive::MEDIA, Keyword::SELF)
            ->add(Directive::OBJECT, Keyword::NONE)
            ->add(Directive::SCRIPT, Keyword::SELF)
            ->add(Directive::STYLE, Keyword::SELF)
            ->add(Directive::WORKER, Keyword::SELF);

        if ($this->requestIsUnder((string) config('pulse.path'))) {
            $this->relaxForPulse($policy);

            return;
        }

        if ($this->requestIsUnder((string) config('horizon.path'))) {
            $policy->add([Directive::FONT, Directive::STYLE], self::BUNNY_FONTS);
        }

        $policy->addNonce(Directive::SCRIPT)->addNonce(Directive::STYLE);
    }

    /**
     * Pulse renders inline styles and scripts without a nonce and its Livewire/Alpine
     * runtime needs eval. A nonce would disable 'unsafe-inline', so none is added here.
     */
    private function relaxForPulse(Policy $policy): void
    {
        $policy
            ->add(Directive::SCRIPT, [Keyword::UNSAFE_INLINE, Keyword::UNSAFE_EVAL])
            ->add(Directive::STYLE, [Keyword::UNSAFE_INLINE, self::BUNNY_FONTS])
            ->add(Directive::FONT, self::BUNNY_FONTS);
    }

    private function requestIsUnder(string $path): bool
    {
        $path = trim($path, '/');

        return $path !== '' && request()->is($path, $path.'/*');
    }
}
