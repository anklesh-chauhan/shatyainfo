<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\GlobalConfiguration\SalesMarketingConfigurationCluster;
use App\Models\VisitOutcome;
use App\Services\Field\FieldChatOutcomeSettings;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class FieldChatPreferences extends Page
{
    protected static ?string $cluster = SalesMarketingConfigurationCluster::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.pages.field-chat-preferences';

    public array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['super_admin', 'administration_admin']);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill(app(FieldChatOutcomeSettings::class)->settings());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Log a visit in Field chat')->schema([
                Toggle::make('require_outcome')->label('Require an outcome before saving'),
                Select::make('outcome_ids')->label('Outcomes offered in chat')
                    ->options(fn (): array => VisitOutcome::query()->orderBy('label')->pluck('label', 'id')->all())
                    ->multiple()->searchable()->preload()->helperText('Leave empty to offer all configured visit outcomes.'),
                Toggle::make('capture_follow_up')->label('Capture a follow-up date mentioned in the visit note'),
            ]),
        ])->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        app(FieldChatOutcomeSettings::class)->store($this->form->getState());
        Notification::make()->success()->title('Field chat preferences saved')->send();
    }
}
