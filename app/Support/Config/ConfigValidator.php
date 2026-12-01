<?php

namespace App\Support\Config;

use AppForge\Schema\Contract;

/**
 * Validates an SDUI config before it is stored or published.
 *
 * Why this is strict to the point of pedantry:
 *
 *  - **Unknown keys are rejected everywhere.** This is the single rule that
 *    keeps credentials out of configs. A config is served to an app binary
 *    anyone can unpack, so it is effectively public; an allowlist means a
 *    well-meaning future feature cannot quietly park an API key in it, and a
 *    hostile client cannot smuggle one past us into a CDN.
 *  - **Actions are a closed vocabulary.** No expression language, no callback
 *    strings. A runtime that executes arbitrary strings from a server is remote
 *    code execution and an App Store rejection.
 *  - **Every URL is scheme-checked.** `javascript:` in an `openUrl` action is
 *    a stored XSS in the panel preview (which renders via react-native-web in
 *    a real browser) before it is anything else.
 *  - **Everything is bounded.** Size, counts, string lengths. The shell
 *    downloads this over mobile data at every cold start.
 *
 * Errors come back keyed by a dotted path (`screens.0.sections.2.props.title`)
 * so the panel can point at the offending control rather than saying "invalid".
 */
class ConfigValidator
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    /**
     * @param  mixed  $config
     * @return array<string, list<string>> empty when valid
     */
    public function validate($config): array
    {
        $this->errors = [];

        if (! $this->isMap($config)) {
            return $this->fail('', 'The config must be an object.');
        }

        $encoded = json_encode($config);
        if ($encoded === false || strlen($encoded) > Contract::limit('maxBytes')) {
            return $this->fail('', 'That config is too large to publish.');
        }

        // Depth, before anything walks this structure. `[[[[[…` is only two
        // bytes per level, so a config well under the size cap can still be
        // 100,000 levels deep — and PHP has no recursion limit, so the
        // navigation-target walk below would take the process down with it.
        // json_decode's depth argument does the check without recursing.
        json_decode($encoded, true, Contract::limit('maxDepth'));
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->fail('', 'That config is nested too deeply.');
        }

        $this->allowOnly($config, '', Contract::fields('config'));

        if (($config['schemaVersion'] ?? null) !== Contract::SCHEMA_VERSION) {
            $this->add('schemaVersion', 'Unsupported schema version.');
        }

        $this->validateShellVersion($config['minShellVersion'] ?? null);
        $this->validateApp($config['app'] ?? null);
        $this->validateTheme($config['theme'] ?? null);

        if (array_key_exists('maintenance', $config) && $config['maintenance'] !== null) {
            $this->validateMaintenance($config['maintenance'], 'maintenance');
        }

        if (array_key_exists('money', $config) && $config['money'] !== null) {
            $this->validateMoney($config['money'], 'money');
        }

        if (array_key_exists('splash', $config) && $config['splash'] !== null) {
            $this->validateSplash($config['splash'], 'splash');
        }

        $screenIds = $this->validateScreens($config['screens'] ?? null);
        $this->validateTabs($config['tabs'] ?? null, $screenIds);

        if (array_key_exists('header', $config) && $config['header'] !== null) {
            $this->validateHeader($config['header'], 'header');
        }
        if (array_key_exists('navigation', $config) && $config['navigation'] !== null) {
            $this->validateNavigation($config['navigation'], 'navigation', $screenIds);
        }

        // Navigation targets are checked last, once every screen id is known.
        // Skipped when the screen list itself failed, or every navigate action
        // in the config would report a dangling target and bury the real error.
        if ($screenIds !== []) {
            $this->validateNavigationTargets($config, $screenIds);
        }

        return $this->errors;
    }

    /* --- Top-level pieces --------------------------------------------- */

    private function validateShellVersion(mixed $value): void
    {
        if (! is_string($value) || ! preg_match(Contract::pattern('shellVersion'), $value)) {
            $this->add('minShellVersion', 'Expected a version like 1.0.0.');
        }
    }

    private function validateApp(mixed $app): void
    {
        if (! $this->isMap($app)) {
            $this->add('app', 'Expected an object.');

            return;
        }

        $this->allowOnly($app, 'app', Contract::fields('app'));
        $this->requireText($app['name'] ?? null, 'app.name', Contract::limit('maxShortText'));

        $slug = $app['slug'] ?? null;
        if (! is_string($slug) || ! preg_match(Contract::pattern('slug'), $slug)) {
            $this->add('app.slug', 'Expected a lowercase slug like sams-pizza.');
        }
    }

    private function validateTheme(mixed $theme): void
    {
        if (! $this->isMap($theme)) {
            $this->add('theme', 'Expected an object.');

            return;
        }

        $this->allowOnly($theme, 'theme', Contract::vocabulary('themeKeys'));

        foreach (Contract::vocabulary('themeKeys') as $key) {
            if ($key === 'cornerRadius') {
                continue;
            }
            $this->requireColor($theme[$key] ?? null, "theme.{$key}");
        }

        $radius = $theme['cornerRadius'] ?? null;
        if (! is_int($radius) || $radius < 0 || $radius > 48) {
            $this->add('theme.cornerRadius', 'Expected a whole number between 0 and 48.');
        }
    }

    /**
     * The off-air switch.
     *
     * `enabled` is required and must be a real boolean — not "true", not 1.
     * This is the one field in the contract whose value decides whether a
     * customer's business is reachable at all, and a truthy string quietly
     * meaning "on" is not a coin worth flipping.
     */
    private function validateMaintenance(mixed $maintenance, string $path): void
    {
        if (! $this->isMap($maintenance)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($maintenance, $path, Contract::fields('maintenance'));
        $this->requireBool($maintenance['enabled'] ?? null, "{$path}.enabled");
        $this->optionalText($maintenance, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($maintenance, 'message', $path, Contract::limit('maxText'));
    }

    /** The screen a customer sees while the app gets ready. */
    private function validateSplash(mixed $splash, string $path): void
    {
        if (! $this->isMap($splash)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($splash, $path, Contract::fields('splash'));
        $this->requireBool($splash['enabled'] ?? null, "{$path}.enabled");
        $this->optionalUrl($splash, 'logoUrl', $path);
        $this->optionalColor($splash, 'backgroundColor', $path);

        foreach (['showName', 'showLoader'] as $flag) {
            if (array_key_exists($flag, $splash) && $splash[$flag] !== null) {
                $this->requireBool($splash[$flag], "{$path}.{$flag}");
            }
        }

        $this->optionalWholeNumber(
            $splash, 'seconds', $path,
            Contract::limit('minSplashSeconds'), Contract::limit('maxSplashSeconds'),
        );
    }

    /** How the app writes prices and what tax its basket adds. */
    private function validateMoney(mixed $money, string $path): void
    {
        if (! $this->isMap($money)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($money, $path, Contract::fields('money'));
        $this->optionalText($money, 'currencySymbol', $path, Contract::limit('maxCurrencySymbol'));
        $this->optionalText($money, 'taxLabel', $path, Contract::limit('maxLabel'));

        if (array_key_exists('taxIncluded', $money) && $money['taxIncluded'] !== null) {
            $this->requireBool($money['taxIncluded'], "{$path}.taxIncluded");
        }

        if (array_key_exists('taxOn', $money) && $money['taxOn'] !== null
            && ! in_array($money['taxOn'], Contract::vocabulary('taxOnModes'), true)) {
            $this->add("{$path}.taxOn", 'Expected one of: '.implode(', ', Contract::vocabulary('taxOnModes')).'.');
        }

        if (array_key_exists('taxRate', $money) && $money['taxRate'] !== null) {
            $rate = $money['taxRate'];

            // A real number, not a numeric string: the basket multiplies by it.
            if ((! is_int($rate) && ! is_float($rate)) || $rate < 0 || $rate > Contract::limit('maxTaxRate')) {
                $this->add("{$path}.taxRate", 'Expected a percentage between 0 and '.Contract::limit('maxTaxRate').'.');
            }
        }
    }

    /** The bar across the top of the app. */
    private function validateHeader(mixed $header, string $path): void
    {
        if (! $this->isMap($header)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($header, $path, Contract::fields('header'));
        $this->requireBool($header['show'] ?? null, "{$path}.show");
        $this->optionalText($header, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalUrl($header, 'logoUrl', $path);

        if (array_key_exists('trailingIcon', $header) && $header['trailingIcon'] !== null) {
            if (! in_array($header['trailingIcon'], Contract::vocabulary('tabIcons'), true)) {
                $this->add("{$path}.trailingIcon", 'Unknown icon.');
            }
        }

        $this->optionalAction($header, 'trailingAction', $path);

        // An icon with nothing behind it is a button that does nothing, which is
        // worse than no button. The panel does not let you create one; this is
        // the guard for everything that is not the panel.
        if (
            ! empty($header['trailingIcon'])
            && empty($header['trailingAction'])
        ) {
            $this->add(
                "{$path}.trailingAction",
                'Choose what this button does, or remove the icon.',
            );
        }
    }

    /**
     * Bottom tabs, a side drawer, or both.
     *
     * @param  list<string>  $screenIds
     */
    private function validateNavigation(mixed $navigation, string $path, array $screenIds): void
    {
        if (! $this->isMap($navigation)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($navigation, $path, Contract::fields('navigation'));

        if (! in_array($navigation['mode'] ?? null, Contract::vocabulary('navigationModes'), true)) {
            $this->add("{$path}.mode", "Expected 'tabs', 'drawer' or 'both'.");
        }

        if (! array_key_exists('drawerItems', $navigation) || $navigation['drawerItems'] === null) {
            // Absent means "same as the tabs", which is always valid.
            return;
        }

        $items = $navigation['drawerItems'];
        if (! is_array($items) || ! array_is_list($items)) {
            $this->add("{$path}.drawerItems", 'Expected a list.');

            return;
        }

        if (count($items) > Contract::limit('maxDrawerItems')) {
            $this->add("{$path}.drawerItems", 'Too many menu entries to be useful.');

            return;
        }

        $ids = [];
        foreach ($items as $index => $item) {
            $itemPath = "{$path}.drawerItems.{$index}";

            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            // Drawer entries are the same shape as tabs on purpose: one editor,
            // one renderer, one thing to get right.
            $this->allowOnly($item, $itemPath, Contract::fields('tab'));
            $id = $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['label'] ?? null, "{$itemPath}.label", Contract::limit('maxLabel'));

            if ($id !== null) {
                if (in_array($id, $ids, true)) {
                    $this->add("{$itemPath}.id", 'Two menu entries share this id.');
                } else {
                    $ids[] = $id;
                }
            }

            if (! in_array($item['icon'] ?? null, Contract::vocabulary('tabIcons'), true)) {
                $this->add("{$itemPath}.icon", 'Unknown icon.');
            }

            $screenId = $item['screenId'] ?? null;
            if (! is_string($screenId) || ! in_array($screenId, $screenIds, true)) {
                $this->add("{$itemPath}.screenId", 'This points at a screen that does not exist.');
            }
        }
    }

    /** @return list<string> the screen ids that validated */
    private function validateScreens(mixed $screens): array
    {
        if (! is_array($screens) || ! array_is_list($screens) || $screens === []) {
            $this->add('screens', 'An app needs at least one screen.');

            return [];
        }

        if (count($screens) > Contract::limit('maxScreens')) {
            $this->add('screens', 'Too many screens.');

            return [];
        }

        $ids = [];
        foreach ($screens as $index => $screen) {
            $path = "screens.{$index}";

            if (! $this->isMap($screen)) {
                $this->add($path, 'Expected an object.');

                continue;
            }

            $this->allowOnly($screen, $path, Contract::fields('screen'));
            $id = $this->requireId($screen['id'] ?? null, "{$path}.id");
            $this->requireText($screen['title'] ?? null, "{$path}.title", Contract::limit('maxShortText'));
            if (array_key_exists('present', $screen)
                && ! in_array($screen['present'], Contract::vocabulary('screenPresentations'), true)
            ) {
                $this->add("{$path}.present", 'Expected page or sheet.');
            }

            if ($id !== null) {
                if (in_array($id, $ids, true)) {
                    // Duplicates make `findScreen` return the first match and
                    // silently strand everything pointing at the second.
                    $this->add("{$path}.id", 'Two screens share this id.');
                } else {
                    $ids[] = $id;
                }
            }

            $this->validateSections($screen['sections'] ?? null, "{$path}.sections");
        }

        return $ids;
    }

    /** @param  list<string>  $screenIds */
    private function validateTabs(mixed $tabs, array $screenIds): void
    {
        if (! is_array($tabs) || ! array_is_list($tabs) || $tabs === []) {
            $this->add('tabs', 'An app needs at least one tab.');

            return;
        }

        if (count($tabs) > Contract::limit('maxTabs')) {
            $this->add('tabs', 'A tab bar fits at most '.Contract::limit('maxTabs').' tabs.');

            return;
        }

        $ids = [];
        foreach ($tabs as $index => $tab) {
            $path = "tabs.{$index}";

            if (! $this->isMap($tab)) {
                $this->add($path, 'Expected an object.');

                continue;
            }

            $this->allowOnly($tab, $path, Contract::fields('tab'));
            $id = $this->requireId($tab['id'] ?? null, "{$path}.id");
            $this->requireText($tab['label'] ?? null, "{$path}.label", 24);

            if ($id !== null) {
                if (in_array($id, $ids, true)) {
                    $this->add("{$path}.id", 'Two tabs share this id.');
                } else {
                    $ids[] = $id;
                }
            }

            if (! in_array($tab['icon'] ?? null, Contract::vocabulary('tabIcons'), true)) {
                // The shell ships a fixed icon set. A config cannot introduce
                // one, and a tab with no icon is a blank square on a phone.
                $this->add("{$path}.icon", 'Unknown icon.');
            }

            $screenId = $tab['screenId'] ?? null;
            if (! is_string($screenId) || ! in_array($screenId, $screenIds, true)) {
                $this->add("{$path}.screenId", 'This tab points at a screen that does not exist.');
            }
        }
    }

    /* --- Sections ------------------------------------------------------ */

    private function validateSections(mixed $sections, string $path): void
    {
        if (! is_array($sections) || ! array_is_list($sections)) {
            $this->add($path, 'Expected a list of sections.');

            return;
        }

        if (count($sections) > Contract::limit('maxSectionsPerScreen')) {
            $this->add($path, 'Too many sections on one screen.');

            return;
        }

        foreach ($sections as $index => $section) {
            $this->validateSection($section, "{$path}.{$index}");
        }
    }

    private function validateSection(mixed $section, string $path, bool $nested = false): void
    {
        if (! $this->isMap($section)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($section, $path, Contract::fields('section'));
        $this->requireId($section['id'] ?? null, "{$path}.id");

        $type = $section['type'] ?? null;
        if (! is_string($type) || ! in_array($type, Contract::vocabulary('sectionTypes'), true)) {
            $this->add("{$path}.type", 'Unknown section type.');

            return;
        }

        if (array_key_exists('style', $section) && $section['style'] !== null) {
            $this->validateSectionStyle($section['style'], "{$path}.style");
        }

        if (array_key_exists('visibleTo', $section)
            && ! in_array($section['visibleTo'], Contract::vocabulary('audiences'), true)
        ) {
            $this->add("{$path}.visibleTo", 'Expected everyone, signedIn or signedOut.');
        }

        $props = $section['props'] ?? null;
        if (! $this->isMap($props)) {
            $this->add("{$path}.props", 'Expected an object.');

            return;
        }

        if ($nested && $type === 'group') {
            $this->add("{$path}.type", 'A group cannot go inside another group.');

            return;
        }

        $this->validateProps($type, $props, "{$path}.props", $nested);
    }

    /**
     * Per-section style. One branch for all twelve section types, because the
     * contract gives them one shared `style` object rather than style keys
     * grafted onto each `props`.
     *
     * Typography is keyed by **role** — title, subtitle, body, label — because
     * a block's heading and its body are deliberately different sizes, and one
     * font size for the whole block collapses that hierarchy.
     *
     * Every bound here has a reason a customer would recognise. Font size is
     * capped because a config must not be able to produce a screen its own
     * customers cannot read; padding is capped because a section that pushes
     * the rest of a screen out of reach is a broken app, not a bold design.
     */
    private function validateSectionStyle(mixed $style, string $path): void
    {
        if (! $this->isMap($style)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($style, $path, Contract::fields('sectionStyle'));

        if (array_key_exists('text', $style) && $style['text'] !== null) {
            $this->validateTextStyles($style['text'], "{$path}.text");
        }

        foreach ([
            'backgroundColor',
            'borderColor',
            'accentColor',
            'buttonColor',
            'buttonTextColor',
        ] as $key) {
            $this->optionalColor($style, $key, $path);
        }

        $size = $style['buttonSize'] ?? null;
        if ($size !== null && ! in_array($size, Contract::vocabulary('buttonSizes'), true)) {
            $this->add("{$path}.buttonSize", "Expected 'small', 'medium' or 'large'.");
        }

        $this->optionalWholeNumber($style, 'buttonRadius', $path, 0, Contract::limit('maxCornerRadius'));
        $this->optionalWholeNumber($style, 'borderWidth', $path, 0, Contract::limit('maxBorderWidth'));
        $this->optionalWholeNumber($style, 'cornerRadius', $path, 0, Contract::limit('maxCornerRadius'));
        foreach ([
            'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
            'marginTop', 'marginRight', 'marginBottom', 'marginLeft',
        ] as $side) {
            $this->optionalWholeNumber($style, $side, $path, 0, Contract::limit('maxPadding'));
        }
    }

    /** Typography, keyed by the named slot it applies to. */
    private function validateTextStyles(mixed $text, string $path): void
    {
        if (! $this->isMap($text)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        // The keys are role names, so the allowlist is the role vocabulary.
        $this->allowOnly($text, $path, Contract::vocabulary('textRoles'));

        foreach ($text as $role => $spec) {
            $rolePath = "{$path}.{$role}";

            if (! $this->isMap($spec)) {
                $this->add($rolePath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($spec, $rolePath, Contract::fields('textStyle'));

            foreach ([
                'fontFamily' => 'fontFamilies',
                'fontWeight' => 'fontWeights',
                'textTransform' => 'textTransforms',
                'textDecoration' => 'textDecorations',
                'textAlign' => 'textAligns',
            ] as $key => $vocabulary) {
                if (! array_key_exists($key, $spec) || $spec[$key] === null) {
                    continue;
                }
                if (! in_array($spec[$key], Contract::vocabulary($vocabulary), true)) {
                    $this->add("{$rolePath}.{$key}", 'Not an option we support.');
                }
            }

            $this->optionalColor($spec, 'color', $rolePath);
            $this->optionalWholeNumber(
                $spec, 'fontSize', $rolePath,
                Contract::limit('minFontSize'), Contract::limit('maxFontSize'),
            );

            foreach (['marginTop', 'marginRight', 'marginBottom', 'marginLeft'] as $side) {
                $this->optionalWholeNumber(
                    $spec, $side, $rolePath, 0, Contract::limit('maxPadding'),
                );
            }
        }
    }

    /** @param array<string, mixed> $bag */
    private function optionalWholeNumber(
        array $bag,
        string $key,
        string $path,
        int $min,
        int $max,
    ): void {
        if (! array_key_exists($key, $bag) || $bag[$key] === null) {
            return;
        }

        $value = $bag[$key];
        if (! is_int($value) || $value < $min || $value > $max) {
            $this->add("{$path}.{$key}", "Expected a whole number between {$min} and {$max}.");
        }
    }

    /** @param array<string, mixed> $props */
    private function validateProps(string $type, array $props, string $path, bool $nested = false): void
    {
        match ($type) {
            'hero' => $this->heroProps($props, $path),
            'category_row' => $this->categoryRowProps($props, $path),
            'product_grid' => $this->productGridProps($props, $path),
            'product_list' => $this->productListProps($props, $path),
            'promo_banner' => $this->promoBannerProps($props, $path),
            'text_block' => $this->textBlockProps($props, $path),
            'image_banner' => $this->imageBannerProps($props, $path),
            'marquee' => $this->marqueeProps($props, $path),
            'video' => $this->videoProps($props, $path),
            'rich_text' => $this->richTextProps($props, $path),
            'profile' => $this->profileProps($props, $path),
            'button_row' => $this->buttonRowProps($props, $path),
            'opening_hours' => $this->openingHoursProps($props, $path),
            'loyalty_card' => $this->loyaltyCardProps($props, $path),
            'booking_cta' => $this->bookingCtaProps($props, $path),
            'contact_block' => $this->contactBlockProps($props, $path),
            'divider' => $this->dividerProps($props, $path),
            'custom_html' => $this->customHtmlProps($props, $path),
            'feature_list' => $this->featureListProps($props, $path),
            'faq' => $this->faqProps($props, $path),
            'link_list' => $this->linkListProps($props, $path),
            'event_list' => $this->eventListProps($props, $path),
            'post_list' => $this->postListProps($props, $path),
            'review_list' => $this->reviewListProps($props, $path),
            'details' => $this->detailsProps($props, $path),
            'photo_carousel' => $this->photoCarouselProps($props, $path),
            'testimonials' => $this->testimonialsProps($props, $path),
            'team' => $this->teamProps($props, $path),
            'container' => $this->containerProps($props, $path),
            'group' => $this->groupProps($props, $path),
            'item_detail' => $this->itemDetailProps($props, $path),
            'cart' => $this->cartProps($props, $path),
            'account' => $this->accountProps($props, $path),
            'orders' => $this->ordersProps($props, $path),
            default => $this->add($path, 'Unknown section type.'),
        };
    }

    /** @param array<string, mixed> $p */
    private function heroProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.hero'));
        $this->requireText($p['title'] ?? null, "{$path}.title", Contract::limit('maxShortText'));
        $this->optionalText($p, 'subtitle', $path, Contract::limit('maxShortText'));
        $this->optionalUrl($p, 'imageUrl', $path);
        $this->optionalColor($p, 'backgroundColor', $path);
        $this->optionalText($p, 'ctaLabel', $path, 40);
        $this->optionalAction($p, 'ctaAction', $path);
        $this->optionalAlignment($p, 'ctaAlign', $path);
    }

    /**
     * Where a button sits across the width.
     *
     * One rule for the row and for every single call to action, because the
     * three values mean the same thing in both places and a second copy is a
     * second chance for the panel and the validator to disagree.
     *
     * @param  array<string, mixed>  $bag
     */
    private function optionalAlignment(array $bag, string $key, string $path): void
    {
        $value = $bag[$key] ?? null;
        if ($value !== null && ! in_array($value, Contract::vocabulary('buttonAlignments'), true)) {
            $this->add("{$path}.{$key}", "Expected 'left', 'center' or 'right'.");
        }
    }

    /** @param array<string, mixed> $p */
    private function categoryRowProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.category_row'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->validateChips($p['chips'] ?? null, "{$path}.chips", required: true);
    }

    /** @param array<string, mixed> $p */
    private function productGridProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.product_grid'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        if (! in_array($p['columns'] ?? null, [2, 3], true)) {
            $this->add("{$path}.columns", 'Expected 2 or 3.');
        }
        $this->requireBool($p['showPrices'] ?? null, "{$path}.showPrices");
        $this->validateItemSource($p['source'] ?? null, "{$path}.source");
        $this->optionalTapProps($p, $path);
        $this->optionalSale($p, $path);
    }

    /** @param array<string, mixed> $p */
    private function productListProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.product_list'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->requireBool($p['showImages'] ?? null, "{$path}.showImages");
        $this->validateItemSource($p['source'] ?? null, "{$path}.source");
        $this->optionalTapProps($p, $path);
        $this->optionalSale($p, $path);
    }

    /**
     * A sale on one product or on a whole menu: a percentage off, optionally
     * until a moment. The phone prices against both, so both are held to
     * what it can do arithmetic with.
     *
     * @param  array<string, mixed>  $owner
     */
    private function optionalSale(array $owner, string $ownerPath): void
    {
        if (! array_key_exists('sale', $owner) || $owner['sale'] === null) {
            return;
        }

        $sale = $owner['sale'];
        $path = "{$ownerPath}.sale";

        if (! $this->isMap($sale)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $this->allowOnly($sale, $path, Contract::fields('sale'));

        $min = Contract::limit('minDiscountPercent');
        $max = Contract::limit('maxDiscountPercent');
        $percent = $sale['discountPercent'] ?? null;

        if (! is_int($percent) || $percent < $min || $percent > $max) {
            $this->add("{$path}.discountPercent", "Expected a whole percentage between {$min} and {$max}.");
        }

        if (array_key_exists('endsAt', $sale) && $sale['endsAt'] !== null) {
            $endsAt = $sale['endsAt'];

            if (! is_string($endsAt)
                || ! preg_match(Contract::pattern('dateTime'), $endsAt)
                || strtotime($endsAt) === false
            ) {
                $this->add("{$path}.endsAt", 'Expected a date and time with a timezone, like 2026-12-01T18:00:00Z.');
            }
        }

        $this->optionalText($sale, 'label', $path, Contract::limit('maxLabel'));
    }

    /** @param array<string, mixed> $p */
    private function promoBannerProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.promo_banner'));
        $this->requireText($p['headline'] ?? null, "{$path}.headline", Contract::limit('maxShortText'));
        $this->optionalText($p, 'body', $path, Contract::limit('maxText'));
        $this->optionalText($p, 'ctaLabel', $path, 40);
        $this->optionalAction($p, 'ctaAction', $path);
        $this->optionalAlignment($p, 'ctaAlign', $path);
        $this->optionalColor($p, 'backgroundColor', $path);
    }

    /** @param array<string, mixed> $p */
    private function textBlockProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.text_block'));
        $this->optionalText($p, 'heading', $path, Contract::limit('maxShortText'));
        $this->requireText($p['body'] ?? null, "{$path}.body", Contract::limit('maxText'));
        if (! in_array($p['align'] ?? null, ['left', 'center'], true)) {
            $this->add("{$path}.align", "Expected 'left' or 'center'.");
        }
    }

    /** @param array<string, mixed> $p */
    private function imageBannerProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.image_banner'));
        $this->requireUrl($p['imageUrl'] ?? null, "{$path}.imageUrl");
        $this->optionalText($p, 'caption', $path, Contract::limit('maxShortText'));

        $this->requireRatio($p['aspectRatio'] ?? null, "{$path}.aspectRatio");

        $this->optionalAction($p, 'action', $path);
    }

    /**
     * A line of words that travels. Words only: how it looks is the block's
     * style, which is validated with every other block's.
     *
     * @param  array<string, mixed>  $p
     */
    private function marqueeProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.marquee'));
        $this->requireText($p['text'] ?? null, "{$path}.text", Contract::limit('maxShortText'));

        if (array_key_exists('speed', $p)) {
            $speed = $p['speed'];
            $min = Contract::limit('minMarqueeSpeed');
            $max = Contract::limit('maxMarqueeSpeed');

            // A number, strictly: "60" from a form would reach the phone as
            // text, and a duration worked out from text is not a duration.
            if ((! is_int($speed) && ! is_float($speed)) || $speed < $min || $speed > $max) {
                $this->add("{$path}.speed", "Expected a speed between {$min} and {$max}.");
            }
        }

        if (array_key_exists('direction', $p)
            && ! in_array($p['direction'], Contract::vocabulary('marqueeDirections'), true)
        ) {
            $this->add("{$path}.direction", 'Expected left or right.');
        }

        $this->optionalAction($p, 'action', $path);
    }

    /**
     * One clip and how it sits. The addresses are held to the same rule as
     * an image's: they end up in a player on the phone.
     *
     * @param  array<string, mixed>  $p
     */
    private function videoProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.video'));
        $this->optionalUrl($p, 'videoUrl', $path);
        $this->optionalUrl($p, 'posterUrl', $path);
        $this->optionalText($p, 'caption', $path, Contract::limit('maxShortText'));
        $this->requireRatio($p['aspectRatio'] ?? null, "{$path}.aspectRatio");

        if (array_key_exists('autoplay', $p) && $p['autoplay'] !== null) {
            $this->requireBool($p['autoplay'], "{$path}.autoplay");
        }
    }

    /**
     * Styled words, as data. Every key of every block and span is on an
     * allowlist and every value is held to a type the phone draws with its
     * own text, which is what keeps this from being a second way to send
     * markup to a phone.
     *
     * @param  array<string, mixed>  $p
     */
    private function richTextProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.rich_text'));

        $blocks = $p['blocks'] ?? null;

        if (! is_array($blocks) || ! array_is_list($blocks)) {
            $this->add("{$path}.blocks", 'Expected a list of lines.');

            return;
        }
        if (count($blocks) > Contract::limit('maxRichBlocks')) {
            $this->add("{$path}.blocks", 'Too much text for one block. Split it into two.');

            return;
        }

        foreach ($blocks as $index => $block) {
            $blockPath = "{$path}.blocks.{$index}";

            if (! $this->isMap($block)) {
                $this->add($blockPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($block, $blockPath, Contract::fields('richBlock'));

            if (! in_array($block['kind'] ?? null, Contract::vocabulary('richBlockKinds'), true)) {
                $this->add("{$blockPath}.kind", 'Expected a kind of line this app can draw.');
            }

            if (array_key_exists('align', $block)
                && ! in_array($block['align'], Contract::vocabulary('textAligns'), true)
            ) {
                $this->add("{$blockPath}.align", 'Expected left, center or right.');
            }

            $this->richSpans($block['spans'] ?? null, "{$blockPath}.spans");
        }
    }

    private function richSpans(mixed $spans, string $path): void
    {
        if (! is_array($spans) || ! array_is_list($spans)) {
            $this->add($path, 'Expected a list.');

            return;
        }
        if (count($spans) > Contract::limit('maxRichSpans')) {
            $this->add($path, 'Too many differently styled pieces in one line.');

            return;
        }

        foreach ($spans as $index => $span) {
            $spanPath = "{$path}.{$index}";

            if (! $this->isMap($span)) {
                $this->add($spanPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($span, $spanPath, Contract::fields('richSpan'));
            // Not requireText: a lone space between a bold word and an italic
            // one is a span of its own, and a real one.
            $text = $span['text'] ?? null;
            if (! is_string($text) || $text === '') {
                $this->add("{$spanPath}.text", 'This is required.');
            } elseif (mb_strlen($text) > Contract::limit('maxText')) {
                $this->add("{$spanPath}.text", 'Keep this under '.Contract::limit('maxText').' characters.');
            }

            foreach (['bold', 'italic', 'underline', 'strike'] as $mark) {
                if (array_key_exists($mark, $span)) {
                    $this->requireBool($span[$mark], "{$spanPath}.{$mark}");
                }
            }

            $this->optionalColor($span, 'color', $spanPath);
            $this->optionalColor($span, 'highlight', $spanPath);
            $this->optionalWholeNumber(
                $span, 'size', $spanPath,
                Contract::limit('minFontSize'), Contract::limit('maxFontSize'),
            );

            if (array_key_exists('font', $span)
                && ! in_array($span['font'], Contract::vocabulary('fontFamilies'), true)
            ) {
                $this->add("{$spanPath}.font", 'Expected default, serif or mono.');
            }

            // Held to http and https here, not the looser rule an image gets:
            // this address is opened, not drawn.
            if (array_key_exists('link', $span)
                && (! is_string($span['link'])
                    || mb_strlen($span['link']) > Contract::limit('maxUrl')
                    || ! preg_match('#^https?://#i', $span['link'])
                    || filter_var($span['link'], FILTER_VALIDATE_URL) === false)
            ) {
                $this->add("{$spanPath}.link", 'Expected a web address starting with http:// or https://.');
            }
        }
    }

    /**
     * The signed-in customer's own details. Only what the owner offers is
     * here; the customer's details never are.
     *
     * @param  array<string, mixed>  $p
     */
    private function profileProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.profile'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        foreach (['askPhone', 'allowPhoto'] as $flag) {
            if (array_key_exists($flag, $p) && $p[$flag] !== null) {
                $this->requireBool($p[$flag], "{$path}.{$flag}");
            }
        }
    }

    /** @param array<string, mixed> $p */
    private function buttonRowProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.button_row'));

        $this->optionalAlignment($p, 'align', $path);

        $buttons = $p['buttons'] ?? null;

        if (! is_array($buttons) || ! array_is_list($buttons) || $buttons === []) {
            $this->add("{$path}.buttons", 'Add at least one button.');

            return;
        }

        if (count($buttons) > Contract::limit('maxButtons')) {
            $this->add("{$path}.buttons", 'Too many buttons in one row.');

            return;
        }

        foreach ($buttons as $index => $button) {
            $buttonPath = "{$path}.buttons.{$index}";
            if (! $this->isMap($button)) {
                $this->add($buttonPath, 'Expected an object.');

                continue;
            }

            $this->validateButton($button, $buttonPath, 'button');
        }
    }

    private function validateButton(array $button, string $path, string $fieldList): void
    {
        $this->allowOnly($button, $path, Contract::fields($fieldList));
        $this->requireId($button['id'] ?? null, "{$path}.id");
        $this->validateAction($button['action'] ?? null, "{$path}.action");

        $icon = $button['icon'] ?? null;
        if ($icon !== null && ! in_array($icon, Contract::vocabulary('tabIcons'), true)) {
            $this->add("{$path}.icon", 'Not an icon we ship.');
        }

        $position = $button['iconPosition'] ?? null;
        if ($position !== null && ! in_array($position, Contract::vocabulary('iconPositions'), true)) {
            $this->add("{$path}.iconPosition", "Expected 'left' or 'right'.");
        }

        $size = $button['size'] ?? null;
        if ($size !== null && ! in_array($size, Contract::vocabulary('buttonSizes'), true)) {
            $this->add("{$path}.size", "Expected 'small', 'medium' or 'large'.");
        }

        if (array_key_exists('fullWidth', $button) && $button['fullWidth'] !== null
            && ! is_bool($button['fullWidth'])) {
            $this->add("{$path}.fullWidth", 'Expected true or false.');
        }

        $this->optionalWholeNumber(
            $button, 'radius', $path, 0, Contract::limit('maxCornerRadius'),
        );

        $hasLabel = is_string($button['label'] ?? null) && trim($button['label']) !== '';
        if ($hasLabel) {
            $this->optionalText($button, 'label', $path, 40);
        } elseif ($icon === null) {
            $this->add("{$path}.label", 'Give the button a label, an icon, or both.');
        }
    }

    /** @param array<string, mixed> $p */
    private function openingHoursProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.opening_hours'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'note', $path, Contract::limit('maxShortText'));

        $rows = $p['rows'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            $this->add("{$path}.rows", 'Expected a list.');

            return;
        }
        if (count($rows) > Contract::limit('maxHoursRows')) {
            $this->add("{$path}.rows", 'Too many rows.');

            return;
        }

        foreach ($rows as $index => $row) {
            $rowPath = "{$path}.rows.{$index}";
            if (! $this->isMap($row)) {
                $this->add($rowPath, 'Expected an object.');

                continue;
            }
            $this->allowOnly($row, $rowPath, Contract::fields('hoursRow'));
            $this->requireText($row['day'] ?? null, "{$rowPath}.day", 40);
            $this->requireText($row['hours'] ?? null, "{$rowPath}.hours", 40);
        }
    }

    /** @param array<string, mixed> $p */
    private function loyaltyCardProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.loyalty_card'));
        $this->requireText($p['title'] ?? null, "{$path}.title", Contract::limit('maxShortText'));
        $this->optionalText($p, 'subtitle', $path, Contract::limit('maxShortText'));
        $this->requireText($p['rewardLabel'] ?? null, "{$path}.rewardLabel", Contract::limit('maxShortText'));

        $required = $p['stampsRequired'] ?? null;
        if (! is_int($required) || $required < 1 || $required > 50) {
            $this->add("{$path}.stampsRequired", 'Expected a whole number between 1 and 50.');
        }

        // A placeholder for the preview only — the shell replaces it with the
        // real count, so it must never exceed what it is a placeholder for.
        $earned = $p['stampsEarned'] ?? null;
        if (! is_int($earned) || $earned < 0) {
            $this->add("{$path}.stampsEarned", 'Expected a whole number of 0 or more.');
        } elseif (is_int($required) && $earned > $required) {
            $this->add("{$path}.stampsEarned", 'Cannot be more than the stamps required.');
        }
    }

    /** @param array<string, mixed> $p */
    private function bookingCtaProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.booking_cta'));

        if (array_key_exists('signInToSend', $p) && $p['signInToSend'] !== null) {
            $this->requireBool($p['signInToSend'], "{$path}.signInToSend");
        }
        $this->requireText($p['title'] ?? null, "{$path}.title", Contract::limit('maxShortText'));
        $this->optionalText($p, 'body', $path, Contract::limit('maxText'));
        $this->requireText($p['ctaLabel'] ?? null, "{$path}.ctaLabel", 40);
        $this->validateAction($p['ctaAction'] ?? null, "{$path}.ctaAction");
        $this->optionalAlignment($p, 'ctaAlign', $path);
        $this->validateChips($p['services'] ?? null, "{$path}.services", required: false);
    }

    /** @param array<string, mixed> $p */
    private function featureListProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.feature_list'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxFeatures'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('feature'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['label'] ?? null, "{$itemPath}.label", Contract::limit('maxShortText'));

            // The icon is optional, but a named one has to be in the set the
            // shell ships or the row draws a gap where a glyph should be.
            if (array_key_exists('icon', $item) && $item['icon'] !== null) {
                if (! in_array($item['icon'], Contract::vocabulary('tabIcons'), true)) {
                    $this->add("{$itemPath}.icon", 'Not an icon we ship.');
                }
            }
        }
    }

    /** @param array<string, mixed> $p */
    private function faqProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.faq'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxFaqs'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('faqItem'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['question'] ?? null, "{$itemPath}.question", Contract::limit('maxShortText'));
            $this->requireText($item['answer'] ?? null, "{$itemPath}.answer", Contract::limit('maxText'));
        }
    }

    /** @param array<string, mixed> $p */
    private function detailsProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.details'));

        if (array_key_exists('signInToSend', $p) && $p['signInToSend'] !== null) {
            $this->requireBool($p['signInToSend'], "{$path}.signInToSend");
        }
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'note', $path, Contract::limit('maxText'));
        $this->optionalText($p, 'ctaLabel', $path, Contract::limit('maxLabel'));
        $this->optionalAlignment($p, 'ctaAlign', $path);

        if (array_key_exists('ctaAction', $p)) {
            $this->validateAction($p['ctaAction'] ?? null, "{$path}.ctaAction");

            if (! array_key_exists('ctaLabel', $p)) {
                $this->add("{$path}.ctaLabel", 'A send button needs a label.');
            }
        } elseif (array_key_exists('ctaLabel', $p)) {
            $this->add("{$path}.ctaAction", 'A send button needs something to do.');
        }

        $fields = $this->boundedList($p['fields'] ?? null, "{$path}.fields", Contract::limit('maxDetailFields'));
        if ($fields === null) {
            return;
        }

        foreach ($fields as $index => $field) {
            $fieldPath = "{$path}.fields.{$index}";
            if (! $this->isMap($field)) {
                $this->add($fieldPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($field, $fieldPath, Contract::fields('detailField'));
            $this->requireId($field['id'] ?? null, "{$fieldPath}.id");
            $this->requireText($field['label'] ?? null, "{$fieldPath}.label", Contract::limit('maxLabel'));
            $this->optionalText($field, 'placeholder', $fieldPath, Contract::limit('maxShortText'));

            if (array_key_exists('kind', $field)
                && ! in_array($field['kind'], Contract::vocabulary('detailKinds'), true)
            ) {
                $this->add("{$fieldPath}.kind", 'Expected line, paragraph, phone or email.');
            }

            if (array_key_exists('required', $field) && $field['required'] !== null) {
                $this->requireBool($field['required'], "{$fieldPath}.required");
            }

            if (array_key_exists('onlyFor', $field)
                && ! in_array($field['onlyFor'], Contract::vocabulary('handovers'), true)
            ) {
                $this->add("{$fieldPath}.onlyFor", 'Expected delivery or pickup.');
            }
        }
    }

    private function reviewListProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.review_list'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxReviews'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('review'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['name'] ?? null, "{$itemPath}.name", Contract::limit('maxShortText'));
            $this->optionalText($item, 'text', $itemPath, Contract::limit('maxText'));
            $this->optionalText($item, 'date', $itemPath, Contract::limit('maxLabel'));

            if (! in_array($item['rating'] ?? null, [1, 2, 3, 4, 5], true)) {
                $this->add("{$itemPath}.rating", 'Expected a whole number from 1 to 5.');
            }
        }
    }

    private function postListProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.post_list'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxPosts'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('post'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['title'] ?? null, "{$itemPath}.title", Contract::limit('maxShortText'));
            $this->optionalText($item, 'excerpt', $itemPath, Contract::limit('maxText'));
            $this->optionalText($item, 'date', $itemPath, Contract::limit('maxLabel'));
            $this->optionalAction($item, 'action', $itemPath);

            if (array_key_exists('imageUrl', $item)) {
                $this->requireUrl($item['imageUrl'] ?? null, "{$itemPath}.imageUrl");
            }
        }
    }

    private function eventListProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.event_list'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxEvents'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('event'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['name'] ?? null, "{$itemPath}.name", Contract::limit('maxLabel'));
            $this->requireText($item['date'] ?? null, "{$itemPath}.date", Contract::limit('maxLabel'));
            $this->optionalText($item, 'time', $itemPath, Contract::limit('maxLabel'));
            $this->optionalText($item, 'place', $itemPath, Contract::limit('maxShortText'));
            $this->optionalText($item, 'description', $itemPath, Contract::limit('maxText'));
            $this->optionalAction($item, 'action', $itemPath);
        }
    }

    /** @param array<string, mixed> $p */
    private function linkListProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.link_list'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxLinks'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('linkItem'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['label'] ?? null, "{$itemPath}.label", Contract::limit('maxLabel'));
            $this->optionalText($item, 'sublabel', $itemPath, Contract::limit('maxShortText'));

            if (array_key_exists('icon', $item)
                && ! in_array($item['icon'], Contract::vocabulary('tabIcons'), true)
            ) {
                $this->add("{$itemPath}.icon", 'Unknown icon.');
            }

            $this->optionalAction($item, 'action', $itemPath);
        }
    }

    /** @param array<string, mixed> $p */
    private function photoCarouselProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.photo_carousel'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->requireRatio($p['aspectRatio'] ?? null, "{$path}.aspectRatio");

        $photos = $this->boundedList($p['photos'] ?? null, "{$path}.photos", Contract::limit('maxPhotos'));
        if ($photos === null) {
            return;
        }

        foreach ($photos as $index => $photo) {
            $photoPath = "{$path}.photos.{$index}";
            if (! $this->isMap($photo)) {
                $this->add($photoPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($photo, $photoPath, Contract::fields('photo'));
            $this->requireId($photo['id'] ?? null, "{$photoPath}.id");
            $this->requireUrl($photo['imageUrl'] ?? null, "{$photoPath}.imageUrl");
            $this->optionalText($photo, 'caption', $photoPath, Contract::limit('maxShortText'));

            if (array_key_exists('itemId', $photo) && $photo['itemId'] !== null) {
                $this->requireId($photo['itemId'], "{$photoPath}.itemId");
            }
        }

        if (array_key_exists('showButtons', $p) && $p['showButtons'] !== null) {
            $this->requireBool($p['showButtons'], "{$path}.showButtons");
        }

        if (array_key_exists('buttonAction', $p)
            && ! in_array($p['buttonAction'], Contract::vocabulary('carouselButtonActions'), true)
        ) {
            $this->add("{$path}.buttonAction", 'Expected view or order.');
        }

        $this->optionalText($p, 'buttonLabel', $path, Contract::limit('maxLabel'));

        // Whether the page exists is checked with every other destination,
        // once all the screens are known.
        if (array_key_exists('itemScreen', $p) && $p['itemScreen'] !== null) {
            $this->requireId($p['itemScreen'], "{$path}.itemScreen");
        }
    }

    /** @param array<string, mixed> $p */
    private function testimonialsProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.testimonials'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        $items = $this->boundedList($p['items'] ?? null, "{$path}.items", Contract::limit('maxTestimonials'));
        if ($items === null) {
            return;
        }

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.items.{$index}";
            if (! $this->isMap($item)) {
                $this->add($itemPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($item, $itemPath, Contract::fields('testimonial'));
            $this->requireId($item['id'] ?? null, "{$itemPath}.id");
            $this->requireText($item['name'] ?? null, "{$itemPath}.name", Contract::limit('maxShortText'));
            $this->requireText($item['quote'] ?? null, "{$itemPath}.quote", Contract::limit('maxText'));
        }
    }

    /** @param array<string, mixed> $p */
    private function teamProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.team'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));

        if (array_key_exists('layout', $p) && ! in_array($p['layout'], Contract::vocabulary('stackDirections'), true)) {
            $this->add("{$path}.layout", 'Unknown layout.');
        }

        $members = $this->boundedList($p['members'] ?? null, "{$path}.members", Contract::limit('maxTeamMembers'));
        if ($members === null) {
            return;
        }

        foreach ($members as $index => $member) {
            $memberPath = "{$path}.members.{$index}";
            if (! $this->isMap($member)) {
                $this->add($memberPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($member, $memberPath, Contract::fields('teamMember'));
            $this->requireId($member['id'] ?? null, "{$memberPath}.id");
            $this->requireText($member['name'] ?? null, "{$memberPath}.name", Contract::limit('maxShortText'));
            $this->optionalText($member, 'role', $memberPath, Contract::limit('maxShortText'));
            $this->optionalUrl($member, 'imageUrl', $memberPath);
        }
    }

    /**
     * A list of items, bounded, or null once an error has been recorded.
     *
     * @return array<int, mixed>|null
     */
    private function boundedList(mixed $value, string $path, int $max, bool $allowEmpty = false): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->add($path, 'Expected a list.');

            return null;
        }
        if ($value === [] && ! $allowEmpty) {
            $this->add($path, 'Add at least one.');

            return null;
        }
        if (count($value) > $max) {
            $this->add($path, 'Too many.');

            return null;
        }

        return $value;
    }

    private function groupProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.group'));

        $direction = $p['direction'] ?? null;
        if ($direction !== null && ! in_array($direction, Contract::vocabulary('stackDirections'), true)) {
            $this->add("{$path}.direction", "Expected 'column' or 'row'.");
        }

        $this->optionalWholeNumber($p, 'gap', $path, 0, Contract::limit('maxGap'));

        $blocks = $this->boundedList(
            $p['blocks'] ?? null, "{$path}.blocks", Contract::limit('maxGroupBlocks'), true,
        );
        if ($blocks === null) {
            return;
        }

        foreach ($blocks as $index => $block) {
            $this->validateSection($block, "{$path}.blocks.{$index}", true);
        }
    }

    /** @param array<string, mixed> $p */
    private function optionalTapProps(array $p, string $path): void
    {
        if (array_key_exists('itemScreen', $p) && $p['itemScreen'] !== null) {
            $this->requireId($p['itemScreen'], "{$path}.itemScreen");
        }

        if (array_key_exists('addOnTap', $p) && $p['addOnTap'] !== null) {
            $this->requireBool($p['addOnTap'], "{$path}.addOnTap");
        }

        if (array_key_exists('searchable', $p) && $p['searchable'] !== null) {
            $this->requireBool($p['searchable'], "{$path}.searchable");
        }
    }

    /** @param array<string, mixed> $p */
    private function cartProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.cart'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'emptyText', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'ctaLabel', $path, 40);
        $this->optionalAction($p, 'ctaAction', $path);

        if (array_key_exists('signInToOrder', $p) && $p['signInToOrder'] !== null) {
            $this->requireBool($p['signInToOrder'], "{$path}.signInToOrder");
        }

        if (array_key_exists('handovers', $p)) {
            $this->validateHandovers($p['handovers'], "{$path}.handovers");
        }

        $this->optionalText($p, 'deliveryNote', $path, Contract::limit('maxText'));
        $this->optionalText($p, 'pickupNote', $path, Contract::limit('maxText'));

        if (array_key_exists('locations', $p) && $p['locations'] !== null) {
            $this->pickupLocations($p['locations'], "{$path}.locations");
        }
    }

    /** Where a customer can collect an order: a name, an address, a number. */
    private function pickupLocations(mixed $value, string $path): void
    {
        $locations = $this->boundedList($value, $path, Contract::limit('maxPickupLocations'), allowEmpty: true);

        foreach ($locations ?? [] as $index => $location) {
            $at = "{$path}.{$index}";

            if (! $this->isMap($location)) {
                $this->add($at, 'Expected an object.');

                continue;
            }

            $this->allowOnly($location, $at, Contract::fields('pickupLocation'));
            $this->requireId($location['id'] ?? null, "{$at}.id");
            $this->requireText($location['name'] ?? null, "{$at}.name", Contract::limit('maxShortText'));
            $this->requireText($location['address'] ?? null, "{$at}.address", Contract::limit('maxShortText'));
            $this->optionalPhone($location, 'phone', $at);
        }
    }

    /**
     * Delivery, pickup, or both, each once. An empty list would be a basket
     * that offers no way to get the food, which no shop means to publish.
     */
    private function validateHandovers(mixed $handovers, string $path): void
    {
        $known = Contract::vocabulary('handovers');

        if (! is_array($handovers) || ! array_is_list($handovers)
            || $handovers === [] || count($handovers) > count($known)) {
            $this->add($path, 'Expected delivery, pickup, or both.');

            return;
        }

        foreach ($handovers as $index => $handover) {
            if (! in_array($handover, $known, true)) {
                $this->add("{$path}.{$index}", 'Expected delivery or pickup.');
            }
        }

        if (count(array_unique($handovers, SORT_REGULAR)) !== count($handovers)) {
            $this->add($path, 'Each way is offered once.');
        }
    }

    /** @param array<string, mixed> $p */
    private function accountProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.account'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'note', $path, Contract::limit('maxShortText'));
        $this->optionalUrl($p, 'privacyUrl', $path);
    }

    /** @param array<string, mixed> $p */
    private function ordersProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.orders'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'note', $path, Contract::limit('maxShortText'));
    }

    /** @param array<string, mixed> $p */
    private function itemDetailProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.item_detail'));
        $this->requireBool($p['showImage'] ?? null, "{$path}.showImage");
        $this->requireBool($p['showPrice'] ?? null, "{$path}.showPrice");
        $this->requireBool($p['showDescription'] ?? null, "{$path}.showDescription");

        if (array_key_exists('aspectRatio', $p)) {
            $this->requireRatio($p['aspectRatio'], "{$path}.aspectRatio");
        }

        $this->optionalText($p, 'ctaLabel', $path, 40);
        $this->optionalAction($p, 'ctaAction', $path);
    }

    /** @param array<string, mixed> $p */
    private function containerProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.container'));
        $this->validateStack($p, $path, 0);
    }

    private function validateStack(array $stack, string $path, int $depth): void
    {
        $direction = $stack['direction'] ?? null;
        if ($direction !== null && ! in_array($direction, Contract::vocabulary('stackDirections'), true)) {
            $this->add("{$path}.direction", "Expected 'column' or 'row'.");
        }

        $this->optionalAlignment($stack, 'align', $path);
        $this->optionalWholeNumber($stack, 'gap', $path, 0, Contract::limit('maxGap'));

        $children = $this->boundedList(
            $stack['children'] ?? null, "{$path}.children", Contract::limit('maxChildren'),
        );
        if ($children === null) {
            return;
        }

        foreach ($children as $index => $child) {
            $childPath = "{$path}.children.{$index}";
            if (! $this->isMap($child)) {
                $this->add($childPath, 'Expected an object.');

                continue;
            }

            $this->validateChild($child, $childPath, $depth);
        }
    }

    /**
     * @param  array<string, mixed>  $child
     */
    private function validateChild(array $child, string $path, int $depth): void
    {
        $type = $child['type'] ?? null;
        if (! is_string($type) || ! in_array($type, Contract::vocabulary('childTypes'), true)) {
            $this->add("{$path}.type", 'Not something we can draw inside a block.');

            return;
        }

        if ($type === 'button') {
            $this->validateButton($child, $path, 'childFields.button');

            return;
        }

        $this->allowOnly($child, $path, Contract::fields("childFields.{$type}"));
        $this->requireId($child['id'] ?? null, "{$path}.id");

        match ($type) {
            'text' => $this->textChild($child, $path),
            'image' => $this->imageChild($child, $path),
            'spacer' => $this->optionalWholeNumber(
                $child, 'size', $path, 0, Contract::limit('maxPadding'),
            ),
            'container' => $depth > 0
                ? $this->add("{$path}.children", 'A box inside a box cannot hold another one.')
                : $this->validateStack($child, $path, $depth + 1),
            default => null,
        };
    }

    /** @param array<string, mixed> $child */
    private function textChild(array $child, string $path): void
    {
        $this->requireText($child['text'] ?? null, "{$path}.text", Contract::limit('maxText'));

        $role = $child['role'] ?? null;
        if ($role !== null && ! in_array($role, Contract::vocabulary('textRoles'), true)) {
            $this->add("{$path}.role", 'Not a text slot we draw.');
        }

        $this->optionalAlignment($child, 'align', $path);
    }

    /** @param array<string, mixed> $child */
    private function imageChild(array $child, string $path): void
    {
        $this->requireUrl($child['imageUrl'] ?? null, "{$path}.imageUrl");

        if (array_key_exists('aspectRatio', $child)) {
            $this->requireRatio($child['aspectRatio'], "{$path}.aspectRatio");
        }

        $this->optionalAction($child, 'action', $path);
    }

    private function requireRatio(mixed $value, string $path): void
    {
        if (! is_int($value) && ! is_float($value)) {
            $this->add($path, 'Expected a number.');
        } elseif ($value <= 0 || $value > 10) {
            $this->add($path, 'Expected a ratio between 0 and 10.');
        }
    }

    private function dividerProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.divider'));

        $variant = $p['variant'] ?? null;
        if ($variant !== null && ! in_array($variant, Contract::vocabulary('dividerVariants'), true)) {
            $this->add("{$path}.variant", 'Not a separator we draw.');
        }
    }

    /**
     * A block of the customer's own markup.
     *
     * The product rule is that a config never carries code — a runtime that
     * executes strings from a server is remote code execution in every
     * installed copy and an App Store rejection. Markup and styling are
     * content, the same as the text and image paths already in here, so the
     * line is drawn at anything that can *run*.
     *
     * These are refused rather than stripped. Quietly removing half of what
     * somebody wrote gives them a block that looks broken for no stated
     * reason; naming it means they can fix it.
     *
     * The renderer is the second half of this: it runs with JavaScript off,
     * so a miss here still cannot execute. Neither half is trusted alone.
     *
     * @param  array<string, mixed>  $p
     */
    private function customHtmlProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.custom_html'));

        $this->requireText($p['html'] ?? null, "{$path}.html", Contract::limit('maxCustomHtml'));
        $this->optionalText($p, 'css', $path, Contract::limit('maxCustomCss'));

        foreach (['html' => 'maxCustomHtml', 'css' => 'maxCustomCss'] as $key => $_) {
            $value = $p[$key] ?? null;

            if (is_string($value)) {
                $this->refuseAnythingThatRuns($value, "{$path}.{$key}");
            }
        }

        $height = $p['height'] ?? null;

        if ($height !== null) {
            $min = Contract::limit('minCustomHeight');
            $max = Contract::limit('maxCustomHeight');

            if (! is_int($height) || $height < $min || $height > $max) {
                $this->add(
                    "{$path}.height",
                    "Expected a whole number of pixels between {$min} and {$max}.",
                );
            }
        }
    }

    /**
     * The closed list of things that turn markup into code.
     *
     * Matched on the raw string rather than a parsed tree on purpose: a parser
     * that disagrees with the one in the phone's web view is a hole, and the
     * safe answer to "this looks like a script" is no, not a second opinion.
     */
    private function refuseAnythingThatRuns(string $value, string $path): void
    {
        $banned = [
            '/<\s*script\b/i' => 'Scripts are not allowed here. This block can style and lay out, but it cannot run code.',
            '/<\s*(iframe|object|embed|applet|frame|frameset)\b/i' => 'Embedding another page or plugin is not allowed here.',
            '/<\s*(form|input|button|textarea|select)\b/i' => 'Use a Form block to collect answers — a form here could not send anywhere.',
            '/<\s*(link|meta|base)\b/i' => 'This block cannot change the page around it.',
            '/\son[a-z]+\s*=/i' => 'Attributes like onclick run code, so they are not allowed.',
            '/javascript\s*:/i' => 'A javascript: address runs code, so it is not allowed.',
            '/vbscript\s*:/i' => 'A vbscript: address runs code, so it is not allowed.',
            '/<\s*\/?\s*(html|head|body)\b/i' => 'Write only the markup for this block, not a whole page.',
            '/@import\b/i' => 'This block cannot pull in another stylesheet.',
            '/expression\s*\(/i' => 'CSS expressions run code, so they are not allowed.',
            '/behaviou?r\s*:/i' => 'CSS behaviours run code, so they are not allowed.',
            '/-moz-binding/i' => 'This binds code to an element, so it is not allowed.',
        ];

        foreach ($banned as $pattern => $message) {
            if (preg_match($pattern, $value) === 1) {
                $this->add($path, $message);

                return;
            }
        }
    }

    /** @param array<string, mixed> $p */
    private function contactBlockProps(array $p, string $path): void
    {
        $this->allowOnly($p, $path, Contract::fields('sectionProps.contact_block'));
        $this->optionalText($p, 'title', $path, Contract::limit('maxShortText'));
        $this->optionalText($p, 'address', $path, Contract::limit('maxText'));
        $this->optionalPhone($p, 'phone', $path);
        $this->optionalUrl($p, 'mapUrl', $path);

        if (array_key_exists('email', $p) && $p['email'] !== null) {
            $email = $p['email'];
            if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->add("{$path}.email", 'Expected an email address.');
            }
        }
    }

    /* --- Shared value types -------------------------------------------- */

    private function validateChips(mixed $chips, string $path, bool $required): void
    {
        if (! is_array($chips) || ! array_is_list($chips)) {
            $this->add($path, 'Expected a list.');

            return;
        }
        if ($required && $chips === []) {
            $this->add($path, 'Add at least one.');

            return;
        }
        if (count($chips) > Contract::limit('maxChips')) {
            $this->add($path, 'Too many.');

            return;
        }

        foreach ($chips as $index => $chip) {
            $chipPath = "{$path}.{$index}";
            if (! $this->isMap($chip)) {
                $this->add($chipPath, 'Expected an object.');

                continue;
            }
            $this->allowOnly($chip, $chipPath, Contract::fields('chip'));
            $this->requireId($chip['id'] ?? null, "{$chipPath}.id");
            $this->requireText($chip['label'] ?? null, "{$chipPath}.label", 40);
            $this->optionalAction($chip, 'action', $chipPath);
        }
    }

    private function validateItemSource(mixed $source, string $path): void
    {
        if (! $this->isMap($source)) {
            $this->add($path, 'Expected an object.');

            return;
        }

        $kind = $source['kind'] ?? null;

        if ($kind === 'literal') {
            $this->allowOnly($source, $path, Contract::fields('itemSourceLiteral'));
            $items = $source['items'] ?? null;

            if (! is_array($items) || ! array_is_list($items)) {
                $this->add("{$path}.items", 'Expected a list.');

                return;
            }
            if (count($items) > Contract::limit('maxItems')) {
                $this->add("{$path}.items", 'Too many items to bake into a config. Use a live source.');

                return;
            }

            foreach ($items as $index => $item) {
                $itemPath = "{$path}.items.{$index}";
                if (! $this->isMap($item)) {
                    $this->add($itemPath, 'Expected an object.');

                    continue;
                }
                $this->allowOnly($item, $itemPath, Contract::fields('item'));
                $this->requireId($item['id'] ?? null, "{$itemPath}.id");

                if (array_key_exists('categoryId', $item)) {
                    $this->requireId($item['categoryId'], "{$itemPath}.categoryId");
                }
                $this->requireText($item['title'] ?? null, "{$itemPath}.title", Contract::limit('maxShortText'));
                $this->optionalText($item, 'subtitle', $itemPath, Contract::limit('maxShortText'));
                // Pre-formatted including currency: the shell does no money maths.
                $this->optionalText($item, 'price', $itemPath, 32);
                $this->optionalUrl($item, 'imageUrl', $itemPath);
                $this->optionalAction($item, 'action', $itemPath);
                $this->optionalItemOptions($item, $itemPath);
                $this->optionalSale($item, $itemPath);

                if (array_key_exists('taxed', $item) && $item['taxed'] !== null) {
                    $this->requireBool($item['taxed'], "{$itemPath}.taxed");
                }
            }

            return;
        }

        if ($kind === 'ref') {
            $this->allowOnly($source, $path, Contract::fields('itemSourceRef'));

            // An opaque key. The shell sends it to our proxy, which attaches
            // the real credential server-side — the credential itself never
            // appears in a config, which is why this is a bare token and not,
            // say, a URL with a query string someone could hide a key in.
            $ref = $source['sourceRef'] ?? null;
            if (! is_string($ref) || ! preg_match(Contract::pattern('sourceRef'), $ref)) {
                $this->add("{$path}.sourceRef", 'Expected a source reference key.');
            }

            if (array_key_exists('limit', $source) && $source['limit'] !== null) {
                $limit = $source['limit'];
                if (! is_int($limit) || $limit < 1 || $limit > Contract::limit('maxItems')) {
                    $this->add("{$path}.limit", 'Expected a whole number between 1 and '.Contract::limit('maxItems').'.');
                }
            }

            return;
        }

        $this->add("{$path}.kind", "Expected 'literal' or 'ref'.");
    }

    /** @param array<string, mixed> $item */
    private function optionalItemOptions(array $item, string $itemPath): void
    {
        if (! array_key_exists('options', $item) || $item['options'] === null) {
            return;
        }

        $options = $item['options'];
        $path = "{$itemPath}.options";

        if (! is_array($options) || ! array_is_list($options)) {
            $this->add($path, 'Expected a list.');

            return;
        }
        if (count($options) > Contract::limit('maxItemOptions')) {
            $this->add($path, 'Too many options on one item.');

            return;
        }

        // The phone keys a pick as option id plus choice id. Two that share
        // one are both picked by a single tap, and both are charged.
        $optionIds = [];

        foreach ($options as $index => $option) {
            $optionPath = "{$path}.{$index}";
            if (! $this->isMap($option)) {
                $this->add($optionPath, 'Expected an object.');

                continue;
            }

            $this->allowOnly($option, $optionPath, Contract::fields('itemOption'));
            $optionId = $this->requireId($option['id'] ?? null, "{$optionPath}.id");
            if ($optionId !== null && in_array($optionId, $optionIds, true)) {
                $this->add("{$optionPath}.id", 'Two options share this id.');
            }
            $optionIds[] = $optionId;
            $this->requireText($option['title'] ?? null, "{$optionPath}.title", Contract::limit('maxLabel'));

            if (! in_array($option['pick'] ?? null, Contract::vocabulary('optionPicks'), true)) {
                $this->add("{$optionPath}.pick", 'Expected one of: '.implode(', ', Contract::vocabulary('optionPicks')).'.');
            }

            $choices = $option['choices'] ?? null;
            $choicesPath = "{$optionPath}.choices";

            // Empty is refused, not skipped: a `one` option with nothing to
            // pick is a product nobody can add to an order.
            if (! is_array($choices) || ! array_is_list($choices) || $choices === []) {
                $this->add($choicesPath, 'Give this option at least one choice.');

                continue;
            }
            if (count($choices) > Contract::limit('maxOptionChoices')) {
                $this->add($choicesPath, 'Too many choices in one option.');

                continue;
            }

            $choiceIds = [];

            foreach ($choices as $at => $choice) {
                $choicePath = "{$choicesPath}.{$at}";
                if (! $this->isMap($choice)) {
                    $this->add($choicePath, 'Expected an object.');

                    continue;
                }

                $this->allowOnly($choice, $choicePath, Contract::fields('itemChoice'));
                $choiceId = $this->requireId($choice['id'] ?? null, "{$choicePath}.id");
                if ($choiceId !== null && in_array($choiceId, $choiceIds, true)) {
                    $this->add("{$choicePath}.id", 'Two choices share this id.');
                }
                $choiceIds[] = $choiceId;
                $this->requireText($choice['label'] ?? null, "{$choicePath}.label", Contract::limit('maxLabel'));
                $this->optionalText($choice, 'price', $choicePath, 32);
            }
        }
    }

    private function validateAction(mixed $action, string $path): void
    {
        if (! $this->isMap($action)) {
            $this->add($path, 'Expected an action.');

            return;
        }

        $type = $action['type'] ?? null;
        if (! is_string($type) || ! in_array($type, Contract::vocabulary('actionTypes'), true)) {
            $this->add("{$path}.type", 'Unknown action.');

            return;
        }

        match ($type) {
            'navigate' => $this->navigateAction($action, $path),
            'openUrl' => $this->openUrlAction($action, $path),
            'share' => $this->shareAction($action, $path),
            'addToCart' => $this->addToCartAction($action, $path),
            'call' => $this->callAction($action, $path),
            'whatsapp' => $this->whatsappAction($action, $path),
            'submitForm' => $this->submitFormAction($action, $path),
            default => $this->add("{$path}.type", 'Unknown action.'),
        };
    }

    /** @param array<string, mixed> $a */
    private function navigateAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.navigate'));
        // Existence is checked in validateNavigationTargets, once all screens
        // are known — order in the config must not matter.
        $this->requireId($a['screenId'] ?? null, "{$path}.screenId");

        // Shape only. Whether the item exists is deliberately not checked: a
        // list filled from a `sourceRef` has items this server has never seen,
        // so the only honest answer at save time is that the id is well formed.
        if (array_key_exists('itemId', $a) && $a['itemId'] !== null) {
            $this->requireId($a['itemId'], "{$path}.itemId");
        }
    }

    /** @param array<string, mixed> $a */
    private function openUrlAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.openUrl'));
        $this->requireUrl($a['url'] ?? null, "{$path}.url");
    }

    /** @param array<string, mixed> $a */
    private function shareAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.share'));
        $this->requireText($a['text'] ?? null, "{$path}.text", Contract::limit('maxShortText'));
        $this->optionalUrl($a, 'url', $path);
    }

    /** @param array<string, mixed> $a */
    private function addToCartAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.addToCart'));

        // Optional: no id means the item the screen is about, which is what a
        // button on a product page has to mean. See the contract's note.
        if (array_key_exists('itemId', $a) && $a['itemId'] !== null) {
            $this->requireId($a['itemId'], "{$path}.itemId");
        }

        if (array_key_exists('quantity', $a) && $a['quantity'] !== null) {
            $quantity = $a['quantity'];
            if (! is_int($quantity) || $quantity < 1 || $quantity > 99) {
                $this->add("{$path}.quantity", 'Expected a whole number between 1 and 99.');
            }
        }

        if (array_key_exists('screenId', $a) && $a['screenId'] !== null) {
            $this->requireId($a['screenId'], "{$path}.screenId");
        }
    }

    /** @param array<string, mixed> $a */
    private function callAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.call'));
        $this->requirePhone($a['phone'] ?? null, "{$path}.phone");
    }

    /** @param array<string, mixed> $a */
    private function whatsappAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.whatsapp'));
        $this->requirePhone($a['phone'] ?? null, "{$path}.phone");
        $this->optionalText($a, 'message', $path, Contract::limit('maxShortText'));
    }

    /** @param array<string, mixed> $a */
    private function submitFormAction(array $a, string $path): void
    {
        $this->allowOnly($a, $path, Contract::fields('actionFields.submitForm'));
        $this->requireId($a['formId'] ?? null, "{$path}.formId");
    }

    /**
     * Walks the whole config for `navigate` actions and checks their targets.
     *
     * Done in a second pass because a section on screen 1 may legitimately
     * navigate to screen 9. A dangling target is a button that does nothing on
     * a real customer's phone — silent, and exactly the kind of thing nobody
     * finds until someone complains.
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $screenIds
     */
    private function validateNavigationTargets(array $config, array $screenIds, string $path = ''): void
    {
        $walk = function (mixed $node, string $at) use (&$walk, $screenIds): void {
            if (! is_array($node)) {
                return;
            }

            if ($this->isMap($node)
                && in_array($node['type'] ?? null, ['navigate', 'addToCart'], true)
                && is_string($node['screenId'] ?? null)
                && ! in_array($node['screenId'], $screenIds, true)
            ) {
                $this->add("{$at}.screenId", 'This points at a screen that does not exist.');
            }

            // A list's `itemScreen` is a destination too, and a customer who
            // deletes the product page leaves every row pointing at nothing.
            if ($this->isMap($node)
                && is_string($node['itemScreen'] ?? null)
                && ! in_array($node['itemScreen'], $screenIds, true)
            ) {
                $this->add("{$at}.itemScreen", 'This points at a screen that does not exist.');
            }

            foreach ($node as $key => $child) {
                $walk($child, $at === '' ? (string) $key : "{$at}.{$key}");
            }
        };

        $walk($config, $path);
    }

    /* --- Primitives ----------------------------------------------------- */

    /**
     * The rule that keeps credentials out of configs: anything not named is
     * refused, rather than stored and forwarded to a CDN.
     *
     * @param  array<string, mixed>  $value
     * @param  list<string>  $allowed
     */
    private function allowOnly(array $value, string $path, array $allowed): void
    {
        foreach (array_keys($value) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $at = $path === '' ? (string) $key : "{$path}.{$key}";
                $this->add($at, 'Unexpected field.');
            }
        }
    }

    private function requireText(mixed $value, string $path, int $max): void
    {
        if (! is_string($value) || trim($value) === '') {
            $this->add($path, 'This is required.');

            return;
        }
        if (mb_strlen($value) > $max) {
            $this->add($path, "Keep this under {$max} characters.");
        }
    }

    /** @param array<string, mixed> $bag */
    private function optionalText(array $bag, string $key, string $path, int $max): void
    {
        if (! array_key_exists($key, $bag) || $bag[$key] === null) {
            return;
        }
        $value = $bag[$key];
        if (! is_string($value)) {
            $this->add("{$path}.{$key}", 'Expected text.');

            return;
        }
        if (mb_strlen($value) > $max) {
            $this->add("{$path}.{$key}", "Keep this under {$max} characters.");
        }
    }

    private function requireId(mixed $value, string $path): ?string
    {
        // Ids end up in React keys, navigation lookups and analytics. Keeping
        // them to a boring character set means they never need escaping.
        if (! is_string($value) || ! preg_match(Contract::pattern('id'), $value)) {
            $this->add($path, 'Expected an id of letters, numbers, dashes or underscores.');

            return null;
        }

        return $value;
    }

    private function requireBool(mixed $value, string $path): void
    {
        if (! is_bool($value)) {
            $this->add($path, 'Expected true or false.');
        }
    }

    private function requireColor(mixed $value, string $path): void
    {
        if (! is_string($value) || ! preg_match(Contract::pattern('hexColor'), $value)) {
            $this->add($path, 'Expected a colour like #0f766e.');
        }
    }

    /** @param array<string, mixed> $bag */
    private function optionalColor(array $bag, string $key, string $path): void
    {
        if (! array_key_exists($key, $bag) || $bag[$key] === null) {
            return;
        }
        $this->requireColor($bag[$key], "{$path}.{$key}");
    }

    /**
     * http and https only.
     *
     * `javascript:` here is stored XSS in the panel preview, which renders the
     * same components through react-native-web in a real browser. `data:` and
     * `file:` are the other usual suspects. There is no legitimate config that
     * needs any of them.
     */
    private function requireUrl(mixed $value, string $path): void
    {
        if (! is_string($value) || $value === '') {
            $this->add($path, 'This is required.');

            return;
        }
        if (mb_strlen($value) > Contract::limit('maxUrl')) {
            $this->add($path, 'That address is too long.');

            return;
        }

        if (str_starts_with($value, '/storage/')) {
            if (! preg_match(Contract::pattern('mediaPath'), $value)) {
                $this->add($path, 'That is not an image on this site.');
            }

            return;
        }

        if (! preg_match('#^https?://#i', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            $this->add($path, 'Expected a web address starting with http:// or https://.');
        }
    }

    /** @param array<string, mixed> $bag */
    private function optionalUrl(array $bag, string $key, string $path): void
    {
        if (! array_key_exists($key, $bag) || $bag[$key] === null) {
            return;
        }
        $this->requireUrl($bag[$key], "{$path}.{$key}");
    }

    private function requirePhone(mixed $value, string $path): void
    {
        // Deliberately loose on format (international numbers vary wildly) and
        // strict on character set, because this string is handed to a dialler.
        if (! is_string($value) || ! preg_match(Contract::pattern('phone'), $value)) {
            $this->add($path, 'Expected a phone number.');
        }
    }

    /** @param array<string, mixed> $bag */
    private function optionalPhone(array $bag, string $key, string $path): void
    {
        if (! array_key_exists($key, $bag) || $bag[$key] === null) {
            return;
        }
        $this->requirePhone($bag[$key], "{$path}.{$key}");
    }

    /** @param array<string, mixed> $bag */
    private function optionalAction(array $bag, string $key, string $path): void
    {
        if (! array_key_exists($key, $bag) || $bag[$key] === null) {
            return;
        }
        $this->validateAction($bag[$key], "{$path}.{$key}");
    }

    /**
     * `json_decode($json, true)` turns both `{}` and `[]` into the same empty
     * PHP array, and `array_is_list([])` is true. Without the empty case here,
     * a section whose props are all optional (contact_block) could never be
     * saved with an empty props object.
     */
    private function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function add(string $path, string $message): void
    {
        $key = $path === '' ? 'config' : "config.{$path}";
        $this->errors[$key][] = $message;
    }

    /**
     * @return array<string, list<string>>
     */
    private function fail(string $path, string $message): array
    {
        $this->add($path, $message);

        return $this->errors;
    }
}
