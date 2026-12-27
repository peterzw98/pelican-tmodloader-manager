<?php

namespace TmodLoaderManager\Filament\Server\Pages;

use App\Enums\{SubuserPermission, TablerIcon};
use App\Filament\Server\Pages\Console;
use App\Models\Server;
use App\Traits\Filament\BlockAccessInConflict;
use Closure;
use Filament\Actions\{Action, ActionGroup};
use Filament\Facades\Filament;
use Filament\Forms\Components\{FileUpload, Textarea, Toggle};
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\{EmbeddedTable, Grid};
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\{ImageColumn, TextColumn};
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, DB, RateLimiter};
use Livewire\Attributes\Locked;
use Throwable;
use TmodLoaderManager\{ApplyPlan, Disk, Operations, Preview, Problem, Workshop};

class Mods extends Page implements HasTable
{
    use BlockAccessInConflict {
        canAccess as private accessibleOutsideConflict;
    }
    use HasTabs;
    use InteractsWithTable;

    private const PER_PAGE = 20;

    protected static ?string $slug = 'tmodloader-mods';

    protected static ?int $navigationSort = 5;

    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::Tree;

    /** Key of the reviewed change. The plan itself stays on the server. */
    #[Locked]
    public ?string $proposal = null;

    private ?array $reviewed = null;

    private false|null|object $operation = false;

    private ?array $state = null;

    private bool $unreachable = false;

    private ?string $refusal = null;

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();
        $user = auth()->user();

        return $server instanceof Server && $user && $user->canAccessTenant($server) && Operations::supported($server)
            && $user->can(SubuserPermission::FileRead, $server) && (static::accessibleOutsideConflict() || Operations::recoverable($server));
    }

    /** The page may close while it is open, for example once an interrupted change is taken back on a server whose installation failed. */
    public function hydrate(): void
    {
        $this->leave();
    }

    private function leave(): void
    {
        if (!static::canAccess()) {
            $this->redirect(Console::getUrl());
        }
    }

    public static function getNavigationLabel(): string
    {
        return self::text('mods');
    }

    public function getTitle(): string
    {
        return self::text('mods');
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getSubheading(): ?string
    {
        return match (true) {
            config('queue.default') !== 'database' => self::text('read_only.setup'),
            $this->server()->isInConflictState() => self::text('read_only.conflict'),
            !Operations::standard($this->server()) => self::text('read_only.startup'),
            !$this->writable() => self::text('read_only.permission'),
            $this->state()['active'] === null => Problem::text(['key' => 'active_invalid', 'replace' => []]),
            default => null,
        };
    }

    private static function text(string $key, array $replace = []): string
    {
        return trans("tmodloader-manager::strings.$key", $replace);
    }

    private function server(): Server
    {
        abort_unless(static::canAccess(), 403);

        return Filament::getTenant();
    }

    private function writable(): bool
    {
        return Operations::permitted($this->server(), auth()->user()) && Operations::standard($this->server());
    }

    /** Latest change of this server, loaded once per request. */
    private function operation(): ?object
    {
        if ($this->operation === false) {
            $this->operation = DB::table('tmm_operations')->where('server', $this->server()->uuid)->latest('id')->first();
            if ($this->operation) {
                $this->operation->plan = json_decode($this->operation->plan, true);
            }
        }

        return $this->operation;
    }

    private function busy(): bool
    {
        return (bool) $this->operation()?->active;
    }

    /** What is installed, loaded once per request. */
    private function state(): array
    {
        if ($this->state === null) {
            $this->state = ['loader' => null, 'mods' => [], 'unknown' => [], 'active' => [], 'last' => null, 'outdated' => [], 'details' => []];
            try {
                $this->state = Operations::state($this->server(), new Disk($this->server())) + $this->state;
            } catch (Throwable $e) {
                $this->unreachable = true;
                report($e);

                return $this->state;
            }
            // Without Steam the page still shows what is installed.
            rescue(function () {
                $ids = array_filter([...array_keys($this->state['mods']), ...$this->state['unknown']], fn ($key) => !str_starts_with((string) $key, 'mods/'));
                $this->state['details'] = Workshop::details(array_map(strval(...), array_values($ids)));
                $this->state['outdated'] = Preview::outdated($this->state['mods'], $this->state['loader']);
            });
        }

        return $this->state;
    }

    private function reload(): void
    {
        $this->operation = false;
        $this->state = null;
    }

    public function mount(): void
    {
        $this->server();
        $this->loadDefaultActiveTab();
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return ['installed' => Tab::make(self::text('tabs.installed'))]
            + (Workshop::searchable() ? ['workshop' => Tab::make('Steam Workshop')] : []);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                TextEntry::make('loader')
                    ->label('tModLoader')
                    ->state(fn () => $this->state()['loader'] ?? self::text('unknown'))
                    ->badge(),
                TextEntry::make('count')
                    ->label(self::text('active'))
                    ->state(fn () => count(array_filter($this->installed(), fn ($mod) => $mod['state'] === 'active')).' / '.count($this->installed()))
                    ->badge(),
                TextEntry::make('operation')
                    ->label(self::text('last_change'))
                    ->visible(fn () => $this->operation() !== null)
                    ->state(fn () => $this->operationLabel())
                    ->helperText(fn () => $this->operationNotes())
                    ->color(fn () => match (true) {
                        $this->operation()->state === 'done' => 'success',
                        in_array($this->operation()->state, ['reverted', 'released'], true) => 'gray',
                        $this->operation()->state === 'blocked', !$this->operation()->active => 'danger',
                        default => 'warning',
                    })
                    ->badge(),
            ]),
            ...(count($this->getTabs()) > 1 ? [$this->getTabsContentComponent()] : []),
            EmbeddedTable::make(),
        ]);
    }

    private function operationLabel(): string
    {
        $key = 'tmodloader-manager::strings.states.'.$this->operation()->state;

        return trans()->has($key) ? trans($key) : self::text('states.failed');
    }

    private function operationNotes(): ?string
    {
        $plan = $this->operation()->plan;
        $notes = $this->operation()->state === 'done' ? self::notes($plan['notes'] ?? []) : [];

        return implode(' ', array_filter([Problem::text($plan['error'] ?? null), ...$notes])) ?: null;
    }

    /** @return string[] */
    private static function notes(array $notes): array
    {
        return array_map(fn ($note) => self::text('notes.'.$note[0], $note[1]), $notes);
    }

    /** @return array<string, array> */
    private function installed(): array
    {
        $state = $this->state();
        $entries = [];
        foreach ($state['mods'] as $key => $mod) {
            $manual = str_starts_with((string) $key, 'mods/');
            $active = in_array($mod['name'], $state['active'] ?? [], true);
            $entries["mod-$key"] = [
                'key' => (string) $key, 'id' => $manual ? null : (string) $key, 'known' => true, 'active' => $active,
                'title' => $state['details'][$key]['title'] ?? $mod['title'] ?? $mod['name'] ?? (string) $key,
                'version' => $mod['version'], 'source' => $manual ? 'manual' : 'workshop', 'outdated' => isset($state['outdated'][$key]),
                'state' => match (true) {
                    !$mod['usable'] => 'incompatible',
                    $mod['side'] === 'Client' => 'client',
                    default => $active ? 'active' : 'inactive',
                },
            ];
        }
        foreach ($state['unknown'] as $key) {
            $manual = str_starts_with((string) $key, 'mods/');
            $entries["mod-$key"] = ['key' => (string) $key, 'id' => $manual ? null : (string) $key, 'known' => false, 'active' => false, 'version' => null,
                'title' => $state['details'][$key]['title'] ?? ($manual ? basename($key, '.tmod') : (string) $key),
                'source' => $manual ? 'manual' : 'workshop', 'outdated' => false, 'state' => 'unknown'];
        }

        return $entries;
    }

    private function entries(string $search, int $page): LengthAwarePaginator
    {
        if ($this->activeTab === 'workshop' && Workshop::searchable()) {
            $result = ['items' => [], 'total' => 0];
            try {
                $result = Workshop::search($search, $this->getTableFilterState('sort')['value'] ?? 'popular', $page, self::PER_PAGE);
            } catch (Problem $e) {
                $this->unreachable = true;
                $this->refusal = $e->getMessage();
            } catch (Throwable $e) {
                $this->unreachable = true;
                report($e);
            }
            $installed = $this->installed();
            $items = [];
            foreach ($result['items'] as $id => $item) {
                $items["item-$id"] = $item + ['key' => (string) $id, 'known' => isset($installed["mod-$id"]), 'state' => $item['client'] ? 'client' : ($installed["mod-$id"]['state'] ?? 'available')];
            }

            return new LengthAwarePaginator($items, $result['total'], self::PER_PAGE, $page);
        }
        $entries = array_filter($this->installed(), fn ($entry) => $search === '' || mb_stripos($entry['title'], $search) !== false);
        uasort($entries, fn ($a, $b) => strcasecmp($a['title'], $b['title']));

        return new LengthAwarePaginator(array_slice($entries, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true), count($entries), self::PER_PAGE, $page);
    }

    public function table(Table $table): Table
    {
        $workshop = fn () => $this->activeTab === 'workshop';
        $installed = fn () => $this->activeTab !== 'workshop';

        return $table
            ->records(fn (?string $search, int $page) => $this->entries(trim((string) $search), $page))
            ->paginated([self::PER_PAGE])
            ->poll(fn () => $this->busy() && $this->operation()->state !== 'blocked' ? '5s' : null)
            ->columns([
                ImageColumn::make('image')->label('')->imageSize(40)->square()->visible($workshop),
                TextColumn::make('title')
                    ->label(self::text('columns.title'))
                    ->searchable()
                    ->wrap()
                    ->extraCellAttributes(['style' => 'min-width: 14rem; overflow-wrap: anywhere'])
                    ->description(fn (array $record) => str($record['description'] ?? '')->limit(120)->toString() ?: null),
                TextColumn::make('version')->label(self::text('columns.version'))->placeholder('–')->visible($installed),
                TextColumn::make('source')
                    ->label(self::text('columns.source'))
                    ->formatStateUsing(fn (string $state) => self::text("source.$state"))
                    ->visibleFrom('md')
                    ->visible($installed),
                TextColumn::make('state')
                    ->label(self::text('columns.state'))
                    ->badge()
                    ->state(fn (array $record) => [$record['state'], ...(($record['outdated'] ?? false) ? ['outdated'] : [])])
                    ->formatStateUsing(fn (string $state) => self::text("entry.$state"))
                    ->color(fn (string $state) => match ($state) {
                        'active' => 'success',
                        'outdated' => 'warning',
                        'incompatible' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('subscriptions')->label(self::text('columns.subscriptions'))->icon(TablerIcon::Download)->numeric()->visibleFrom('lg')->visible($workshop),
                TextColumn::make('size')
                    ->label(self::text('columns.size'))
                    ->formatStateUsing(fn (int $state) => self::size($state))
                    ->visibleFrom('xl')
                    ->visible($workshop),
                TextColumn::make('updated')
                    ->label(self::text('columns.updated'))
                    ->formatStateUsing(fn (int $state) => Carbon::createFromTimestamp($state)->diffForHumans())
                    ->visibleFrom('2xl')
                    ->visible($workshop),
            ])
            ->filters([
                SelectFilter::make('sort')
                    ->label(self::text('sort.label'))
                    ->options(['popular' => self::text('sort.popular'), 'updated' => self::text('sort.updated')])
                    ->default('popular')
                    ->selectablePlaceholder(false)
                    ->visible($workshop),
            ])
            ->recordUrl(fn (array $record) => ($record['id'] ?? null) ? 'https://steamcommunity.com/sharedfiles/filedetails/?id='.$record['id'] : null, true)
            ->recordActions([
                $this->changeAction('install', fn (array $record) => $this->preview('add')->add([$record['key']]))
                    ->icon(TablerIcon::Download)
                    ->visible(fn (array $record) => $record['state'] === 'available'),
                $this->changeAction('update', fn (array $record) => $this->preview('update')->update($record['key']))
                    ->icon(TablerIcon::Refresh)
                    ->color('warning')
                    ->visible(fn (array $record) => $record['outdated'] ?? false),
                $this->changeAction('enable', fn (array $record) => $this->preview('enable')->toggle($record['key'], true))
                    ->icon(TablerIcon::PlayerPlay)
                    ->visible(fn (array $record) => $installed() && $record['state'] === 'inactive'),
                $this->changeAction('disable', fn (array $record) => $this->preview('disable')->toggle($record['key'], false))
                    ->icon(TablerIcon::PlayerPause)
                    ->color('gray')
                    ->visible(fn (array $record) => $installed() && $record['known'] && $record['active']),
                $this->changeAction('remove', fn (array $record) => $this->preview('remove')->remove($record['key']))
                    ->icon(TablerIcon::Trash)
                    ->color('danger')
                    ->visible(fn (array $record) => $installed() && $record['known']),
            ])
            ->emptyStateIcon(TablerIcon::Packages)
            ->emptyStateHeading(fn () => self::text('empty.'.($this->unreachable ? 'unreachable' : ($workshop() ? 'results' : 'installed'))))
            ->emptyStateDescription(fn () => $this->refusal);
    }

    private static function size(int $bytes): string
    {
        return $bytes < 1000000 ? '< 1 MB' : number_format($bytes / 1000000, 0, '', ' ').' MB';
    }

    protected function getHeaderActions(): array
    {
        $stuck = fn () => $this->operation() !== null && Operations::stuck($this->operation());

        return [
            Action::make('retry')
                ->label(self::text('actions.retry'))
                ->icon(TablerIcon::Refresh)
                ->color('warning')
                ->visible(fn () => $this->operation() !== null && Operations::retryable($this->operation()))
                ->authorize(fn () => Operations::mayRecover($this->server(), auth()->user()))
                ->action(function () {
                    (new ApplyPlan($this->operation()->id))->retry($this->server());
                    $this->reload();
                }),
            Action::make('release')
                ->label(self::text('actions.release'))
                ->icon(TablerIcon::LockOpen)
                ->color('danger')
                ->visible($stuck)
                ->authorize(fn () => Operations::mayRecover($this->server(), auth()->user()))
                ->requiresConfirmation()
                ->modalDescription(self::text('modals.release'))
                ->action(function () {
                    try {
                        Operations::release($this->server(), auth()->user(), $this->operation()->id);
                    } catch (Problem $e) {
                        $this->fail($e->getMessage(), 'warning');
                    }
                    $this->reload();
                    $this->leave();
                }),
            $this->changeAction('scan', fn () => $this->preview('scan')->scan())
                ->icon(TablerIcon::FileSearch)
                ->visible(fn () => $this->writable() && $this->state()['unknown']),
            $this->changeAction('update_all', fn () => $this->preview('update')->update())
                ->label(fn () => self::text('actions.update_all', ['count' => count($this->state()['outdated'])]))
                ->icon(TablerIcon::Refresh)
                ->color('warning')
                ->visible(fn () => $this->writable() && $this->state()['outdated']),
            $this->inputAction('upload', [
                FileUpload::make('files')
                    ->label(self::text('upload.files'))
                    ->helperText(self::text('upload.help'))
                    ->multiple()
                    ->maxFiles(2)
                    ->maxSize(1024)
                    ->required()
                    ->storeFiles(false),
            ], fn (array $data) => $this->preview('list')->upload(array_map(fn ($file) => $file->get(), array_values($data['files']))))
                ->icon(TablerIcon::Upload),
            $this->inputAction('add', [
                Textarea::make('links')
                    ->label(self::text('add.links'))
                    ->helperText(self::text('add.help'))
                    ->rows(4)
                    ->maxLength(50000)
                    ->required(),
            ], fn (array $data) => $this->preview('add')->add(\TmodLoaderManager\Lists::links($data['links'])))
                ->icon(TablerIcon::Plus),
            ActionGroup::make([
                $this->changeAction('undo', fn () => $this->preview('undo')->undo())
                    ->icon(TablerIcon::ArrowBackUp)
                    ->visible(fn () => $this->writable() && ($last = $this->state()['last']) && Preview::reversible($last->plan)),
            ]),
            // Opened by the two dialogs above once the change is known.
            $this->changeAction('confirm', null)->extraAttributes(['class' => 'hidden']),
        ];
    }

    private function preview(string $action): Preview
    {
        return new Preview($this->server(), auth()->user(), $action);
    }

    /** A dialog for input, followed by the dialog with the exact changes. */
    private function inputAction(string $name, array $fields, Closure $plan): Action
    {
        return Action::make($name)
            ->label(self::text("actions.$name"))
            ->disabled(fn () => $this->busy())
            ->authorize(fn () => $this->writable())
            ->modalWidth('lg')
            ->modalSubmitActionLabel(self::text('actions.next'))
            ->schema($fields)
            ->action(function (Action $action, array $data) use ($plan) {
                $this->propose($this->attempt(fn () => $plan($data)));
                if ($this->proposal === null) {
                    $action->halt();
                }
                $this->replaceMountedAction('confirm');
            });
    }

    /** Opens a dialog with the exact changes and queues them once confirmed. */
    private function changeAction(string $name, ?Closure $plan): Action
    {
        return Action::make($name)
            ->label(self::text("actions.$name"))
            ->tooltip(self::text("actions.$name", ['count' => '']))
            ->disabled(fn () => $this->busy())
            ->authorize(fn () => $this->writable())
            ->modalHeading(fn (?array $record = null) => self::text("modals.$name", ['name' => $record['title'] ?? '']))
            ->modalSubmitActionLabel(self::text('actions.confirm'))
            ->modalWidth('lg')
            ->schema([
                TextEntry::make('changes')->label(self::text('modals.changes'))->state(fn () => $this->changes())->listWithLineBreaks(),
                TextEntry::make('hint')->label(self::text('modals.notes'))->hiddenLabel()->state(fn () => $this->hints())->listWithLineBreaks()->color('gray'),
                Toggle::make('backup')
                    ->label(self::text('modals.backup'))
                    ->helperText(fn () => match (true) {
                        !Operations::canBackup($this->server()) => self::text('modals.backup_impossible'),
                        (bool) ($this->reviewed()['risky'] ?? false) => self::text('modals.backup_required'),
                        default => null,
                    })
                    ->disabled(fn () => !Operations::canBackup($this->server()) || ($this->reviewed()['risky'] ?? false)),
                Toggle::make('start')->label(self::text('modals.start')),
            ])
            ->mountUsing(function (Action $action, ?Schema $schema, ?array $record = null) use ($plan) {
                if ($plan) {
                    $this->propose($this->attempt(fn () => $plan($record ?? [])));
                }
                if ($this->reviewed() === null) {
                    $action->cancel();
                }
                $schema?->fill(['backup' => Operations::canBackup($this->server()) && $this->reviewed()['action'] !== 'scan', 'start' => $this->reviewed()['running']]);
            })
            ->action(function (Action $action, array $data) {
                if (!$this->submit((bool) ($data['backup'] ?? true), (bool) ($data['start'] ?? false))) {
                    $action->halt();
                }
            });
    }

    private function attempt(Closure $plan): ?array
    {
        abort_unless($this->writable(), 403);
        if (!RateLimiter::attempt('tmm:preview:'.$this->server()->uuid, 15, fn () => true)) {
            $this->fail(self::text('notifications.rate_limit'));

            return null;
        }
        try {
            return $plan();
        } catch (Problem $e) {
            $this->fail($e->getMessage(), 'warning');
        } catch (Throwable $e) {
            report($e);
            $this->fail(self::text('notifications.unavailable'));
        }

        return null;
    }

    private function submit(bool $backup, bool $start): bool
    {
        abort_unless($this->proposal && $this->writable(), 403);
        try {
            Operations::submit($this->server(), auth()->user(), $this->reviewed() ?? throw new Problem('outdated'), $backup, $start);
        } catch (Problem $e) {
            $this->fail($e->getMessage(), 'warning');

            return false;
        } catch (Throwable $e) {
            report($e);
            $this->fail(self::text('notifications.unavailable'));

            return false;
        }
        $this->propose(null);
        $this->reload();
        Notification::make()->title(self::text('notifications.queued'))->body(self::text('notifications.queued_body'))->success()->send();

        return true;
    }

    /** A refused change is a warning, a technical failure is an error. */
    private function fail(string $message, string $status = 'danger'): void
    {
        Notification::make()->title(self::text('notifications.failed'))->body(e($message))->status($status)->send();
    }

    private function propose(?array $plan): void
    {
        if ($this->proposal !== null) {
            Cache::forget("tmm:proposal:$this->proposal");
        }
        $this->reviewed = $plan;
        $this->proposal = $plan['request'] ?? null;
        if ($plan) {
            Cache::put("tmm:proposal:$this->proposal", $plan, 600);
        }
    }

    private function reviewed(): ?array
    {
        return $this->reviewed ??= $this->proposal === null ? null : Cache::get("tmm:proposal:$this->proposal");
    }

    /** @return string[] */
    private function changes(): array
    {
        if (!$plan = $this->reviewed()) {
            return [];
        }
        $title = fn ($key) => $plan['before'][$key]['title'] ?? $plan['before'][$key]['name'] ?? $this->state()['details'][$key]['title'] ?? (string) $key;
        $lines = [];
        if ($plan['load']) {
            $lines[] = self::text('changes.total', ['count' => count($plan['load']), 'size' => self::size(array_sum(array_column($plan['load'], 'size')))]);
        }
        foreach ($plan['load'] as $id => $item) {
            $lines[] = self::text(isset($plan['before'][$id]) ? 'changes.update' : 'changes.add', ['name' => $item['title'], 'size' => self::size($item['size'])]);
        }
        foreach (isset($plan['on']) ? [] : array_diff($plan['change']['enable'] ?? [], array_map(strval(...), array_keys($plan['load']))) as $key) {
            if (!in_array($plan['before'][$key]['name'] ?? null, $this->state()['active'] ?? [], true)) {
                $lines[] = self::text('changes.enable', ['name' => $title($key)]);
            }
        }
        foreach ($plan['remove'] as $key) {
            $lines[] = self::text('changes.remove', ['name' => $title($key)]);
        }
        $titles = array_column($plan['before'], 'title', 'name');
        foreach ($plan['on'] ?? [] as $name) {
            $lines[] = self::text('changes.enable', ['name' => $titles[$name] ?? $name]);
        }
        foreach ($plan['off'] ?? [] as $name) {
            $lines[] = self::text('changes.disable', ['name' => $titles[$name] ?? $name]);
        }
        if (isset($plan['undo'])) {
            $lines[] = self::text('changes.undo');
        }

        return $lines ?: [self::text($plan['action'] === 'scan' ? 'changes.scan' : 'changes.none')];
    }

    /** @return string[] */
    private function hints(): array
    {
        if (!$plan = $this->reviewed()) {
            return [];
        }

        return [
            ...self::notes($plan['notes']),
            ...($plan['running'] ? [self::text('hints.stop')] : []),
            ...($plan['load'] ? [self::text('hints.code')] : []),
            ...($plan['load'] && !Workshop::searchable() ? [self::text('hints.dependencies')] : []),
            ...(isset($plan['undo']) ? [self::text('hints.undo')] : []),
        ];
    }
}
