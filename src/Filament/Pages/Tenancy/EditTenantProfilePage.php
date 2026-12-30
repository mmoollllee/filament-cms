<?php

namespace Mmoollllee\Cms\Filament\Pages\Tenancy;

use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rules\Unique;
use Livewire\Attributes\Locked;
use Mmoollllee\Cms\Cms;
use Mmoollllee\Cms\Concerns\Tenant\HasSpamQuestions;
use Mmoollllee\Cms\Enums\SocialNetwork;
use Mmoollllee\Cms\Enums\TenantVisibility;
use Mmoollllee\Cms\Filament\Concerns\GuardsRecordWrites;
use Mmoollllee\Cms\Filament\Forms\MediaField;
use Mmoollllee\Cms\Http\Middleware\ResolveTenantFromHost;
use Mmoollllee\Cms\Policies\TenantPolicy;
use Mmoollllee\Cms\Support\Analytics\Umami;
use Mmoollllee\Cms\Support\Media\MediaFolders;
use Mmoollllee\Cms\Support\Media\MediaUrlResolver;
use Mmoollllee\Cms\Support\Tenancy\TenantDomain;
use Mmoollllee\Filami\Filami;

/**
 * Shared tenant profile page (branding, contact, SEO/social). The concrete
 * tenant model is resolved via {@see Cms::tenantModel()}; the page assumes that
 * model exposes the branding statics normalizeSocialLinks(), defaultBrandingTenant()
 * and the DEFAULT_PRIMARY_COLOR constant (documented engine assumptions).
 *
 * Apps extend this and customize via the hook methods: {@see tenantFields()},
 * {@see companyExtraFields()}, {@see contactExtraSections()} and
 * {@see mutateExtraProfileData()}.
 */
class EditTenantProfilePage extends EditTenantProfile
{
    use GuardsRecordWrites;

    /** The stored Umami website id as this form last knew it ({@see followUmamiWebsiteId()}). */
    #[Locked]
    public ?string $knownUmamiWebsiteId = null;

    /**
     * Tenant columns this page persists. Subclasses extend via {@see tenantFields()}.
     *
     * @return list<string>
     */
    protected function tenantFields(): array
    {
        return [
            'name',
            // Listed only for users who may change it. handleRecordUpdate()
            // intersects the submitted data with this list, so the omission IS
            // the server-side guard — a crafted request cannot write a column
            // that never reaches the intersection.
            ...($this->canManageDomain() ? ['primary_domain'] : []),
            // The same guard for the visibility: omitted for anyone who may not
            // change it, so a crafted request cannot write the column.
            ...($this->canManageVisibility() ? ['visibility'] : []),
            'brand_name',
            'brand_claim',
            'logo_path',
            'secondary_logo_path',
            'mail_logo_path',
            'favicon_path',
            'primary_color',
            'company_name',
            'legal_name',
            'contact_email',
            'contact_phone',
            'street',
            'postal_code',
            'city',
            'country',
            'default_seo_title',
            'default_seo_description',
            'default_og_image_path',
            'social_links',
            ...($this->usesSpamQuestions() ? ['spam_questions'] : []),
            ...(Umami::installed() ? ['umami_url', 'umami_website_id', 'umami_replay'] : []),
        ];
    }

    /**
     * Whether the tenant model opts into tenant-configurable spam questions
     * (the {@see HasSpamQuestions} trait). When true, this page renders + persists
     * the "Spam-Schutz" section automatically — no app subclass needed.
     */
    protected function usesSpamQuestions(): bool
    {
        return in_array(HasSpamQuestions::class, class_uses_recursive(Cms::tenantModel()), true);
    }

    /**
     * Who may repoint a tenant at another domain.
     *
     * Superadmins only, and deliberately not part of the tenant policy: host
     * resolution answers with the first tenant whose primary_domain equals the
     * request host, so this one field decides which site serves a domain. In
     * the hands of a tenant admin it is a way to take over a sibling tenant's
     * traffic — a strictly bigger power than editing one's own site.
     *
     * Override in an app subclass to widen or narrow it.
     */
    protected function canManageDomain(): bool
    {
        // Filament::auth(), not auth(): a panel may run its own guard, and
        // reading the default one there hides the field from real superadmins.
        $user = Filament::auth()->user();
        $userClass = Cms::userModel();

        return $user instanceof $userClass && $user->isSuperadmin();
    }

    /**
     * Who may open the site to the public, or close it again.
     *
     * Asks {@see TenantPolicy::changeVisibility()} — an admin of the site, or a
     * superadmin — so an app can tighten or widen it by registering its own
     * tenant policy, like the page's access itself.
     */
    protected function canManageVisibility(): bool
    {
        $user = Filament::auth()->user();
        $userClass = Cms::userModel();
        $tenantClass = Cms::tenantModel();

        return $user instanceof $userClass
            && $this->tenant instanceof $tenantClass
            && $user->can('changeVisibility', $this->tenant);
    }

    /**
     * Reduce an entered domain to the bare host {@see ResolveTenantFromHost}
     * compares against. Thin wrapper over the shared rule so an app subclass
     * (and the tests) still have a hook here.
     */
    public static function normalizeDomain(?string $value): ?string
    {
        return TenantDomain::normalize($value);
    }

    public static function getLabel(): string
    {
        return 'Seiten-Einstellungen';
    }

    public function mount(): void
    {
        $this->tenant = Filament::getTenant();
        $tenantClass = Cms::tenantModel();

        abort_unless($this->tenant instanceof $tenantClass, 404);
        abort_if(! static::canView($this->tenant), 403);

        $this->fillForm();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Seiten-Einstellungen')
                    ->persistTabInQueryString('settings')
                    ->tabs([
                        Tab::make('Marke')
                            ->schema([
                                Section::make('Markenauftritt')
                                    ->description('Name, Slogan, Logos und Farbe der Website. Leere Felder übernehmen die Werte der Haupt-Website.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('name')
                                            ->label('Name der Website')
                                            ->helperText('Für das Panel, etwa in der Auswahl der Websites. Nach außen nur, solange es keinen Anzeigenamen gibt.')
                                            ->required()
                                            ->live(onBlur: true)
                                            ->maxLength(255),
                                        TextInput::make('brand_name')
                                            ->label('Anzeigename')
                                            ->live(onBlur: true)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('brand_name'))
                                            ->maxLength(255)
                                            ->helperText(fn (Get $get): HtmlString => $this->textFieldHelperText(
                                                field: 'brand_name',
                                                configuredValue: $get('brand_name'),
                                                description: 'So heißt die Website nach außen: in Seitentiteln, Footer, E-Mails und für Suchmaschinen.',
                                            )),
                                        TextInput::make('brand_claim')
                                            ->label('Slogan')
                                            ->live(onBlur: true)
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('brand_claim'))
                                            ->helperText(fn (Get $get): HtmlString => $this->textFieldHelperText(
                                                field: 'brand_claim',
                                                configuredValue: $get('brand_claim'),
                                            ))
                                            ->columnSpanFull(),
                                        MediaField::image(
                                            'logo_path',
                                            legacyDirectory: fn (): string => $this->tenantUploadDirectory('branding'),
                                            folderKey: MediaFolders::BRANDING,
                                            imageEditor: true,
                                        )
                                            ->label('Logo')
                                            ->live()
                                            ->helperText(fn (Get $get): HtmlString => $this->assetFieldHelperText(
                                                field: 'logo_path',
                                                configuredValue: $get('logo_path'),
                                                defaultText: 'Im Kopf der Website, im Menü und im Panel.',
                                            )),
                                        MediaField::image(
                                            'secondary_logo_path',
                                            legacyDirectory: fn (): string => $this->tenantUploadDirectory('branding'),
                                            folderKey: MediaFolders::BRANDING,
                                            imageEditor: true,
                                        )
                                            ->label('Zweites Logo')
                                            ->helperText(fn (Get $get): HtmlString => $this->assetFieldHelperText(
                                                field: 'secondary_logo_path',
                                                configuredValue: $get('secondary_logo_path'),
                                                defaultText: 'Für eine zweite Stelle, die die Website vorsieht, etwa den Footer.',
                                            )),
                                        MediaField::image(
                                            'mail_logo_path',
                                            legacyDirectory: fn (): string => $this->tenantUploadDirectory('branding'),
                                            folderKey: MediaFolders::BRANDING,
                                            imageEditor: true,
                                        )
                                            ->label('E-Mail-Logo')
                                            // Raster only: SVG doesn't render in Gmail/Outlook. Optional — when
                                            // empty, e-mails use the inherited mail logo, else the logo if
                                            // it is a raster image, otherwise the brand name is shown as text.
                                            ->acceptedFileTypes(MediaField::RASTER_IMAGE_TYPES)
                                            ->helperText(fn (Get $get): HtmlString => $this->assetFieldHelperText(
                                                field: 'mail_logo_path',
                                                configuredValue: $get('mail_logo_path')
                                            )),
                                        MediaField::image(
                                            'favicon_path',
                                            legacyDirectory: fn (): string => $this->tenantUploadDirectory('branding'),
                                            folderKey: MediaFolders::BRANDING,
                                        )
                                            ->label('Favicon')
                                            ->acceptedFileTypes(MediaField::FAVICON_TYPES)
                                            ->helperText(fn (Get $get): HtmlString => $this->assetFieldHelperText(
                                                field: 'favicon_path',
                                                configuredValue: $get('favicon_path'),
                                                defaultText: 'Quadratisch, mind. 96×96 px. SVG, PNG oder ICO.',
                                            )),
                                        ColorPicker::make('primary_color')
                                            ->label('Hauptfarbe')
                                            ->hex()
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedPrimaryColorPlaceholder())
                                            ->helperText(fn (Get $get): HtmlString => $this->primaryColorHelperText(
                                                configuredValue: $get('primary_color'),
                                                defaultText: 'Für Buttons, Links und Akzente der Website und des Panels.',
                                            )),
                                    ]),
                                // One section for both, each field behind its own gate: a
                                // tenant admin may change the visibility but not the domain.
                                // The heading names only what the user gets to see.
                                Section::make(fn (): string => match (true) {
                                    ! $this->canManageVisibility() => 'Domain',
                                    ! $this->canManageDomain() => 'Sichtbarkeit',
                                    default => 'Domain & Sichtbarkeit',
                                })
                                    ->visible(fn (): bool => $this->canManageDomain() || $this->canManageVisibility())
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('primary_domain')
                                            ->label('Domain')
                                            ->visible(fn (): bool => $this->canManageDomain())
                                            ->rules(TenantDomain::rules())
                                            // Normalized on blur rather than only on save, so the
                                            // value the uniqueness rule checks is the value that
                                            // will be stored — and the editor sees the shortening
                                            // happen instead of discovering it afterwards. Falls
                                            // back to the raw input when nothing host-shaped is
                                            // left, so a paste this cannot read is reported by
                                            // validation instead of being wiped from the field.
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(fn (?string $state, Set $set): mixed => $set(
                                                'primary_domain',
                                                static::normalizeDomain($state) ?? $state,
                                            ))
                                            ->unique(
                                                table: fn (): string => (new (Cms::tenantModel()))->getTable(),
                                                column: 'primary_domain',
                                                modifyRuleUsing: fn (Unique $rule): Unique => $rule->ignore($this->tenant),
                                            )
                                            ->helperText('DNS und vHost müssen bereits auf diese Installation zeigen.'),
                                        Select::make('visibility')
                                            ->label('Sichtbarkeit')
                                            ->visible(fn (): bool => $this->canManageVisibility())
                                            ->required()
                                            ->options(TenantVisibility::options()),
                                    ]),
                            ]),
                        Tab::make('Kontakt')
                            ->schema([
                                Section::make('Unternehmen')
                                    ->description('Firmenname und öffentlich sichtbare Kontaktdaten. Leere Felder übernehmen die Werte der Haupt-Website.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('company_name')
                                            ->label('Firmenname')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('company_name')),
                                        TextInput::make('legal_name')
                                            ->label('Rechtlicher Name')
                                            ->helperText('Mit Rechtsform, falls er vom Firmennamen abweicht.')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('legal_name')),
                                        TextInput::make('contact_email')
                                            ->label('E-Mail-Adresse')
                                            ->email()
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('contact_email')),
                                        TextInput::make('contact_phone')
                                            ->label('Telefonnummer')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('contact_phone')),
                                        ...$this->companyExtraFields(),
                                    ]),
                                Section::make('Adresse')
                                    ->description('Leere Felder übernehmen die Werte der Haupt-Website.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('street')
                                            ->label('Straße & Nr.')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('street'))
                                            ->columnSpanFull(),
                                        TextInput::make('postal_code')
                                            ->label('PLZ')
                                            ->maxLength(32)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('postal_code')),
                                        TextInput::make('city')
                                            ->label('Stadt')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('city')),
                                        TextInput::make('country')
                                            ->label('Land')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('country')),
                                    ]),
                                ...$this->spamQuestionsSections(),
                                ...$this->contactExtraSections(),
                            ]),
                        Tab::make('SEO & Social Media')
                            ->schema([
                                Section::make('Standardwerte für Suchmaschinen')
                                    ->description('Titel, Beschreibung und Vorschaubild für Seiten ohne eigene Angaben, auch beim Teilen in sozialen Netzwerken. Leere Felder übernehmen die Werte der Haupt-Website.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('default_seo_title')
                                            ->label('Seitentitel')
                                            ->maxLength(255)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('default_seo_title')),
                                        MediaField::image(
                                            'default_og_image_path',
                                            legacyDirectory: fn (): string => $this->tenantUploadDirectory('seo'),
                                            folderKey: MediaFolders::BRANDING,
                                            imagePreviewHeight: '100',
                                            imageEditor: true,
                                        )
                                            ->label('Vorschaubild')
                                            ->helperText(fn (Get $get): HtmlString => $this->assetFieldHelperText(
                                                field: 'default_og_image_path',
                                                configuredValue: $get('default_og_image_path'),
                                            )),
                                        Textarea::make('default_seo_description')
                                            ->label('Beschreibung')
                                            ->rows(4)
                                            ->fallbackPlaceholder(fn (): string => $this->resolvedTextPlaceholder('default_seo_description'))
                                            ->helperText(fn (Get $get): HtmlString => $this->textFieldHelperText(
                                                field: 'default_seo_description',
                                                configuredValue: $get('default_seo_description'),
                                            ))
                                            ->columnSpanFull(),
                                    ]),
                                Section::make('Social-Media-Links')
                                    ->description('Ohne eigene Links übernimmt die Website die der Haupt-Website.')
                                    ->schema([
                                        Repeater::make('social_links')
                                            ->hiddenLabel()
                                            ->addActionLabel('Link hinzufügen')
                                            ->defaultItems(0)
                                            ->reorderable(false)
                                            ->columns(2)
                                            ->schema([
                                                Select::make('network')
                                                    ->label('Netzwerk')
                                                    ->options(SocialNetwork::options())
                                                    ->required(),
                                                TextInput::make('url')
                                                    ->label('URL')
                                                    ->url()
                                                    ->required()
                                                    ->maxLength(255),
                                            ])
                                            ->helperText(fn (Get $get): HtmlString => $this->socialLinksHelperText($get('social_links')))
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        ...$this->analyticsTabs(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The "Statistik" tab — rendered only when mmoollllee/filami is installed.
     *
     * Both fields are optional: blank means "use the configured instance"
     * (UMAMI_URL) and "let provisioning fill this in". Filling them in by hand
     * is what makes the integration usable without touching .env at all —
     * a server plus a website id is everything the tracking snippet needs.
     *
     * @return array<int, Tab>
     */
    protected function analyticsTabs(): array
    {
        if (! Umami::installed()) {
            return [];
        }

        return [
            Tab::make('Statistik')
                ->schema([
                    Section::make('Umami')
                        ->description('Datenschutzfreundliche Reichweitenmessung ohne Cookies. Leer lassen, wenn die zentral konfigurierte Instanz genutzt wird.')
                        ->columns(2)
                        ->schema([
                            // The tracking snippet is gated by environment and
                            // by these two fields; without this line a site
                            // that is configured but silently not tracking
                            // looks broken.
                            Placeholder::make('umami_status')
                                ->label('Status')
                                ->content(fn (): string => Filami::inactiveReason($this->currentTenant())
                                    ?? __('filami::status.active'))
                                ->columnSpanFull(),
                            TextInput::make('umami_url')
                                ->label('Umami-Server')
                                ->url()
                                ->maxLength(255)
                                ->fallbackPlaceholder(fn (): ?string => Filami::url())
                                ->helperText('Adresse der Umami-Installation, z. B. https://analytics.example.com. Leer = zentral konfigurierter Server.'),
                            TextInput::make('umami_website_id')
                                ->label('Website-ID')
                                ->maxLength(255)
                                ->placeholder('z. B. 94db1cb1-74f4-4a40-ad6c-962362670409')
                                ->helperText('Wird beim Anlegen der Seite automatisch vergeben. Manuell eintragen, um eine bestehende Umami-Website zu verwenden.'),
                            Toggle::make('umami_replay')
                                ->label('Sitzungsaufzeichnung & Heatmaps')
                                ->helperText('Lädt Umamis Recorder-Skript zusätzlich. Muss in Umami für diese Website ebenfalls aktiviert sein. Achtung: Aufzeichnungen sind deutlich weniger anonym als reine Seitenaufrufe — Datenschutzerklärung prüfen.')
                                ->columnSpanFull(),
                        ]),
                ]),
        ];
    }

    /**
     * The spam-protection section — rendered only when the tenant model uses
     * {@see HasSpamQuestions}. Editing here feeds the public-form {@see \Mmoollllee\Cms\
     * Support\Livewire\Concerns\WithSpamQuiz} rotating quiz.
     *
     * @return array<int, Component>
     */
    protected function spamQuestionsSections(): array
    {
        if (! $this->usesSpamQuestions()) {
            return [];
        }

        return [
            Section::make('Spam-Schutz')
                ->description('Sicherheitsfragen für die Formulare. Bei jedem Aufruf wird zufällig eine gewählt. Leer = Standardfragen; weitere Websites übernehmen diese, solange sie keine eigenen haben.')
                ->schema([
                    Repeater::make('spam_questions')
                        ->hiddenLabel()
                        ->addActionLabel('Sicherheitsfrage hinzufügen')
                        ->defaultItems(0)
                        ->reorderable(false)
                        ->columns(2)
                        ->schema([
                            TextInput::make('question')
                                ->label('Frage')
                                ->required()
                                ->maxLength(255),
                            TextInput::make('answer')
                                ->label('Antwort(en)')
                                ->helperText('Mehrere akzeptierte Antworten mit Komma trennen, z. B. „7, sieben“.')
                                ->required()
                                ->maxLength(255),
                        ])
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * Extra fields appended to the "Unternehmen" section of the "Kontakt" tab, after
     * the phone number: contact data of the site's own, such as an emergency number.
     * Their columns go into {@see tenantFields()} as well.
     *
     * @return array<int, Component>
     */
    protected function companyExtraFields(): array
    {
        return [];
    }

    /**
     * Extra sections appended to the "Kontakt" tab. Override in an app subclass to add
     * project-specific sections (the built-in spam section is added separately).
     *
     * @return array<int, Component>
     */
    protected function contactExtraSections(): array
    {
        return [];
    }

    /**
     * Gates the page AND the tenant-menu entry. The rule itself lives in
     * {@see TenantPolicy::update()} (any tenant member,
     * Admin or Editor) so an app can tighten or widen it by registering its own
     * tenant policy — no page subclass needed.
     */
    public static function canView(Model $tenant): bool
    {
        $user = auth()->user();
        $tenantClass = Cms::tenantModel();
        $userClass = Cms::userModel();

        if (! $tenant instanceof $tenantClass || ! $user instanceof $userClass) {
            return false;
        }

        return $user->can('update', $tenant);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $tenantClass = Cms::tenantModel();
        $data['social_links'] = $tenantClass::normalizeSocialLinks($data['social_links'] ?? []);

        return $this->mutateExtraProfileData($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $tenantClass = Cms::tenantModel();
        $data['social_links'] = $tenantClass::normalizeSocialLinks($data['social_links'] ?? []);

        return $this->mutateExtraProfileData($data);
    }

    /**
     * Hook for app-specific profile fields. Called by both the fill and save mutators.
     * Normalizes spam_questions automatically when the tenant model uses
     * {@see HasSpamQuestions}; override (calling parent) for further app fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateExtraProfileData(array $data): array
    {
        if ($this->usesSpamQuestions() && array_key_exists('spam_questions', $data)) {
            $tenantClass = Cms::tenantModel();
            $data['spam_questions'] = $tenantClass::normalizeSpamQuestions($data['spam_questions'] ?? []);
        }

        return $data;
    }

    /**
     * Refused once the settings were saved elsewhere since this form loaded: a save
     * writes every column of {@see tenantFields()}, so it would put the old values back.
     */
    public function save(): void
    {
        if (! $this->assertSafeToWrite()) {
            return;
        }

        parent::save();

        $this->stampRecordFingerprint();
    }

    public function hydrate(): void
    {
        parent::hydrate();

        $this->followUmamiWebsiteId();
    }

    public function dehydrate(): void
    {
        $this->followUmamiWebsiteId();
    }

    /**
     * Provisioning stores the website's id from a queued job, mostly while the form is open:
     * a save that changes the name or the domain is what queues it. So the field takes over
     * the stored id until somebody types another or empties it. Left as it was loaded, the
     * next save would put the old id back.
     */
    protected function followUmamiWebsiteId(): void
    {
        if (! Umami::installed()) {
            return;
        }

        $storedId = $this->currentTenant()?->getAttribute('umami_website_id');

        // Compared as strings: the browser sends an emptied field as '', stored as null.
        if ((string) ($this->data['umami_website_id'] ?? null) === (string) $this->knownUmamiWebsiteId) {
            $this->data['umami_website_id'] = $storedId;
        }

        $this->knownUmamiWebsiteId = $storedId;
    }

    /** {@see GuardsRecordWrites}: this page keeps its record in `$tenant`. */
    protected function guardedRecord(): ?Model
    {
        return $this->currentTenant();
    }

    /**
     * Only a column this page writes can be overwritten by it, so a change to any
     * other one must not hold up the save. Nor does a new Umami id: the form takes
     * it over ({@see followUmamiWebsiteId()}).
     *
     * @return list<string>
     */
    protected function fingerprintIgnoredAttributes(): array
    {
        return array_values(array_diff(
            array_keys($this->currentTenant()?->getAttributes() ?? []),
            array_diff($this->tenantFields(), ['umami_website_id']),
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $tenantClass = Cms::tenantModel();

        if (! $record instanceof $tenantClass) {
            return $record;
        }

        $record->update(array_intersect_key($data, array_flip($this->tenantFields())));

        return $record->refresh();
    }

    /**
     * Follow the tenant when its domain moves.
     *
     * The panel is domain-scoped (`tenantDomain('{tenant:primary_domain}')`), so
     * saving a new domain takes this page's own URL out from under it: the next
     * request to the old host resolves no tenant and 404s — with the edit already
     * committed, which is the worst moment to lose the panel.
     *
     * Triggered by the domain actually changing, not by the request host
     * differing from it: an install reachable under an alias would otherwise
     * bounce the editor to the canonical host on every unrelated save.
     *
     * refresh() in handleRecordUpdate() re-reads the row but does NOT reset the
     * dirty state — it calls setRawAttributes() + syncOriginal(), while
     * `$changes` is only ever written by syncChanges() — so wasChanged() still
     * answers for this save.
     */
    protected function getRedirectUrl(): ?string
    {
        return $this->tenant?->wasChanged('primary_domain')
            ? static::getUrl(tenant: $this->tenant)
            : null;
    }

    protected function tenantUploadDirectory(string $segment): string
    {
        $tenant = $this->tenant;
        $tenantClass = Cms::tenantModel();

        abort_unless($tenant instanceof $tenantClass, 404);

        return "tenants/{$tenant->site_key}/{$segment}";
    }

    protected function resolvedPrimaryColorPlaceholder(): string
    {
        $tenantClass = Cms::tenantModel();

        return $this->tenantWithout('primary_color')?->resolvedPrimaryColor() ?? constant($tenantClass.'::DEFAULT_PRIMARY_COLOR');
    }

    protected function assetFieldHelperText(string $field, mixed $configuredValue, ?string $defaultText = null): HtmlString
    {
        return new HtmlString(view('cms::tenancy.branding-default-helper', [
            'description' => $defaultText,
            'defaultDomain' => $this->defaultBrandingDomain(),
            'showDefaultPreview' => blank($configuredValue),
            'previewUrl' => $this->defaultAssetUrl($field),
            'previewType' => 'asset',
        ])->render());
    }

    protected function primaryColorHelperText(mixed $configuredValue, ?string $defaultText = null): HtmlString
    {
        return new HtmlString(view('cms::tenancy.branding-default-helper', [
            'description' => $defaultText,
            'defaultDomain' => $this->defaultBrandingDomain(),
            'showDefaultPreview' => blank($configuredValue),
            'previewColor' => $this->resolvedPrimaryColorPlaceholder(),
            'previewType' => 'color',
            // The main site has nobody to take a color from.
            'source' => $this->currentTenant()?->isBrandingSource() ? 'Standardfarbe' : null,
        ])->render());
    }

    protected function textFieldHelperText(string $field, mixed $configuredValue, ?string $description = null, ?string $fallback = null): HtmlString
    {
        return new HtmlString(view('cms::tenancy.branding-default-helper', [
            'description' => $description,
            'defaultDomain' => $this->defaultBrandingDomain(),
            'showDefaultPreview' => blank($configuredValue),
            'previewType' => 'text',
            'previewText' => $this->defaultTextValue($field, $fallback),
        ])->render());
    }

    protected function socialLinksHelperText(mixed $configuredValue): HtmlString
    {
        $previewText = collect($this->tenantWithout('social_links')?->resolvedSocialLinksForDisplay() ?? [])
            ->map(fn (array $link): string => "{$link['label']}: {$link['url']}")
            ->implode("\n");

        return new HtmlString(view('cms::tenancy.branding-default-helper', [
            'defaultDomain' => $this->defaultBrandingDomain(),
            'showDefaultPreview' => blank($configuredValue),
            'previewType' => 'text',
            'previewText' => filled($previewText) ? $previewText : null,
            'emptyMessage' => 'Es sind keine Social-Media-Links zum Übernehmen hinterlegt.',
        ])->render());
    }

    protected function defaultBrandingDomain(): string
    {
        $tenantClass = Cms::tenantModel();

        return $tenantClass::defaultBrandingTenant()?->primary_domain ?? '–';
    }

    protected function defaultAssetUrl(string $field): ?string
    {
        $tenantClass = Cms::tenantModel();
        $brandingTenant = $tenantClass::defaultBrandingTenant();

        if (! $brandingTenant instanceof $tenantClass) {
            return null;
        }

        if ($brandingTenant->is($this->currentTenant())) {
            $brandingTenant = $this->tenantWithout($field);
        }

        return match ($field) {
            'logo_path' => $brandingTenant->resolvedMainLogoUrl(),
            'secondary_logo_path' => $brandingTenant->resolvedSecondaryLogoUrl(),
            // The effective mail logo the tenant inherits (dedicated mail logo, else the
            // raster main-logo fallback) — what its e-mails will actually show.
            'mail_logo_path' => $brandingTenant->resolvedMailLogoUrl(),
            'favicon_path' => $brandingTenant->resolvedFaviconUrl(),
            'default_og_image_path' => $brandingTenant->resolvedDefaultOgImageUrl(),
            default => null,
        };
    }

    protected function currentTenant(): ?Model
    {
        $tenantClass = Cms::tenantModel();

        return $this->tenant instanceof $tenantClass ? $this->tenant : null;
    }

    /**
     * The tenant as the form stands, as if $field were empty: its resolved*() methods then
     * answer with what the site uses without a value of its own. Every placeholder and
     * preview of an inherited value reads from here, as the stored tenant would hand a
     * field its own value back until the emptied field is saved. A copy, so the record
     * stays as it is.
     */
    protected function tenantWithout(string $field): ?Model
    {
        $tenant = $this->currentTenant();

        return $tenant === null
            ? null
            : (clone $tenant)->forceFill([...$this->unsavedFallbackValues(), $field => null]);
    }

    /**
     * The form's values of the columns other fields fall back to: the names and the claim
     * make up the company name and the SEO title, the logo stands in for the e-mail logo.
     * These fields are live, so what falls back to them follows before the form is saved.
     *
     * @return array<string, mixed>
     */
    protected function unsavedFallbackValues(): array
    {
        $values = Arr::only($this->data ?? [], ['name', 'brand_name', 'brand_claim']);

        // Required, so the site never goes without: an empty one is about to be typed.
        if (blank($values['name'] ?? null)) {
            unset($values['name']);
        }

        // From the field, not from the raw state: whatever the browser sent, the picker
        // only finds files of this site.
        if ($logo = $this->form->getComponentByStatePath('logo_path', withHidden: true)) {
            $values['logo_path'] = MediaUrlResolver::normalize($logo->getState());
        }

        return $values;
    }

    protected function resolvedTextPlaceholder(string $field, ?string $fallback = null): string
    {
        return $this->resolvedTextValue($field, $fallback) ?? '';
    }

    protected function defaultTextValue(string $field, ?string $fallback = null): ?string
    {
        $tenant = $this->currentTenant();
        $tenantClass = Cms::tenantModel();
        $brandingTenant = $tenantClass::defaultBrandingTenant();

        if (! $tenant instanceof $tenantClass || ! $brandingTenant instanceof $tenantClass || $brandingTenant->is($tenant)) {
            return null;
        }

        return match ($field) {
            'brand_name' => $brandingTenant->displayName(),
            'brand_claim' => $brandingTenant->resolvedBrandClaim(),
            'default_seo_title' => $brandingTenant->resolvedDefaultSeoTitle(),
            'default_seo_description' => $brandingTenant->resolvedDefaultSeoDescription(),
            'company_name' => (string) $brandingTenant->resolvedSiteSetting('company_name', $brandingTenant->displayName()),
            default => $this->normalizedTextValue($brandingTenant->resolvedSiteSetting($field, $fallback)),
        };
    }

    protected function resolvedTextValue(string $field, ?string $fallback = null): ?string
    {
        $tenant = $this->tenantWithout($field);

        if ($tenant === null) {
            return null;
        }

        return match ($field) {
            'brand_name' => $tenant->displayName(),
            'brand_claim' => $tenant->resolvedBrandClaim(),
            'default_seo_title' => $tenant->resolvedDefaultSeoTitle(),
            'default_seo_description' => $tenant->resolvedDefaultSeoDescription(),
            'company_name' => (string) $tenant->resolvedSiteSetting('company_name', $tenant->displayName()),
            default => $this->normalizedTextValue($tenant->resolvedSiteSetting($field, $fallback)),
        };
    }

    protected function normalizedTextValue(mixed $value): ?string
    {
        if (is_array($value)) {
            return $value === [] ? null : json_encode($value);
        }

        $resolvedValue = trim((string) $value);

        return filled($resolvedValue) ? $resolvedValue : null;
    }
}
