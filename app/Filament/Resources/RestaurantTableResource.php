<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RestaurantTableResource\Pages;
use App\Models\RestaurantTable;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Columns\ImageColumn;
use App\Services\Restaurant\QrZipService;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\Layout\Split;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class RestaurantTableResource extends Resource
{
    protected static ?string $model = RestaurantTable::class;
    protected static ?string $navigationIcon = 'heroicon-o-qr-code';
    protected static ?string $navigationLabel = 'Tables & QR Setup';
    protected static ?string $navigationGroup = 'Restaurant Table Setup';

    public static function canAccess(): bool
    {
        return auth()->check()
            && auth()->user()->restaurant_id !== null
            && in_array(auth()->user()->role->name, ['restaurant_admin', 'manager', 'branch_admin']);
    }

    public static function getTableLimitInfo(?\App\Models\User $user = null): array
    {
        $user = $user ?? auth()->user();
        if (!$user || !$user->restaurant_id) {
            return [
                'limit' => 0,
                'currentCount' => 0,
                'remaining' => 0,
                'isLimitReached' => false,
                'contactPerson' => 'Super Admin',
                'entityName' => 'Restaurant',
                'branchId' => null,
            ];
        }

        $restaurant = $user->restaurant;
        $isBranchUser = ($user->isBranchAdmin() || $user->isManager()) && !empty($user->branch_id);
        $branch = $isBranchUser ? ($user->branch ?? \App\Models\Branch::find($user->branch_id)) : null;

        $tableQuery = \App\Models\RestaurantTable::where('restaurant_id', $user->restaurant_id);

        if ($isBranchUser && $branch) {
            $limit = (int) ($branch->table_limits ?? 0);
            $currentCount = $tableQuery->where('branch_id', $branch->id)->count();
            $contactPerson = 'Restaurant Admin';
            $entityName = $branch->name ?? 'Branch';
            $branchId = $branch->id;
        } else {
            $limit = (int) ($restaurant?->table_limits ?? 0);
            $currentCount = $tableQuery->whereNull('branch_id')->count();
            $contactPerson = 'Super Admin';
            $entityName = $restaurant?->name ?? 'Restaurant';
            $branchId = null;
        }

        $remaining = $limit > 0 ? max(0, $limit - $currentCount) : PHP_INT_MAX;
        $isLimitReached = $limit > 0 && $currentCount >= $limit;

        return [
            'limit' => $limit,
            'currentCount' => $currentCount,
            'remaining' => $remaining,
            'isLimitReached' => $isLimitReached,
            'contactPerson' => $contactPerson,
            'entityName' => $entityName,
            'branchId' => $branchId,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();
        $query = parent::getEloquentQuery()
            ->where('restaurant_id', $user->restaurant_id);

        if ($user->isRestaurantAdmin()) {
            $query->whereNull('branch_id');
        } elseif ($user->isBranchAdmin() || $user->isManager()) {
            $query->where('branch_id', $user->branch_id);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('table_number')
                    ->label('Table Number')
                    ->required()
                    ->maxLength(20),

                Forms\Components\TextInput::make('seating_capacity')
                    ->numeric()
                    ->default(1)
                    ->minValue(1)
                    ->required(),

                Forms\Components\Toggle::make('is_active')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        $bgImageUrl = asset('images/bg.png');

        return $table
            ->heading(new HtmlString('
                <style>
                    html, body, .fi-layout, .fi-main, .fi-page {
                        background-color: transparent !important;
                        background: transparent !important;
                    }
                    body::before {
                        content: "";
                        position: fixed;
                        top: 0; left: 0; right: 0; bottom: 0;
                        background-image: url("' . $bgImageUrl . '") !important;
                        background-size: cover !important;
                        background-position: center !important;
                        background-attachment: fixed !important;
                        opacity: 0.15 !important;
                        z-index: -999 !important;
                        pointer-events: none;
                    }
                    .fi-ta-ctn {
                        background: rgba(255, 255, 255, 0.55) !important;
                        backdrop-filter: blur(18px) saturate(150%) !important;
                        -webkit-backdrop-filter: blur(18px) saturate(150%) !important;
                        border: 1.5px solid #000000 !important;
                        border-radius: 1.25rem !important;
                        box-shadow: 0 8px 32px rgba(42, 71, 149, 0.10) !important;
                        overflow: hidden !important;
                    }
                    .dark .fi-ta-ctn { background: rgba(15, 15, 20, 0.75) !important; border-color: #000 !important; }
                    .fi-ta-record {
                        background: rgba(255, 255, 255, 0.40) !important;
                        border: 1.5px solid #000000 !important;
                        border-radius: 12px !important;
                        transition: all 0.3s ease !important;
                        cursor: pointer !important;
                        margin: 0.5rem !important;
                    }
                    .fi-ta-record:hover {
                        transform: translateY(-4px) !important;
                        border-color: #f16b3f !important;
                        box-shadow: 0 10px 24px rgba(241, 107, 63, 0.18) !important;
                        background: rgba(255, 255, 255, 0.60) !important;
                    }
                    .fi-ta-header-toolbar {
                        background: rgba(252, 236, 221, 0.45) !important;
                        border-bottom: 1.5px solid #000000 !important;
                        padding: 1rem !important;
                    }
                    .fi-ta-header-cell-label { color: #2a4795 !important; font-weight: 900 !important; text-transform: uppercase !important; }
                    .fi-ta-record .fi-ta-actions button:nth-of-type(1) {
                        background-color: #2a4795 !important; color: #ffffff !important; border: 1.5px solid #000 !important; border-radius: 8px !important;
                    }
                    .fi-ta-record .fi-ta-actions button:nth-of-type(1):hover { background-color: #456aba !important; }
                    .fi-ta-record .fi-ta-actions button:nth-of-type(2) {
                        color: #ef4444 !important; background-color: rgba(239, 68, 68, 0.05) !important; border: 1.5px solid #ef4444 !important; border-radius: 8px !important;
                    }
                    .fi-ta-record .fi-ta-actions button:nth-of-type(2):hover { background-color: rgba(239, 68, 68, 0.1) !important; }
                </style>
                <span style="font-size: 1.5rem; font-weight: 900; color: #2a4795; font-family: Poppins, sans-serif; letter-spacing: 0.02em;">Tables & QR Setup Dashboard</span>
            '))
            ->contentGrid([
                'md' => 2,
                'xl' => 4,
                '2xl' => 5,
            ])
            ->columns([
                Stack::make([
                    Split::make([
                        Stack::make([
                            Tables\Columns\TextColumn::make('table_number')
                                ->label('Table Details')
                                ->formatStateUsing(function ($state, $record) {
                                    // 🌟 Clean "T-" and "Table-" from state to show beautifully
                                    $cleanState = str_replace(['Table-', 'Table - ', 'Table ', 'T-', 't-'], '', $state);
                                    $finalState = is_numeric(trim($cleanState)) ? sprintf('%02d', trim($cleanState)) : trim($cleanState);

                                    return new HtmlString("
                                        <div style='display: flex; flex-direction: column;'>
                                            <span style='font-size: 1.4rem; font-weight: 900; color: #2a4795;'>Table-{$finalState}</span>
                                            <span style='font-size: 0.7rem; font-weight: 800; color: #f16b3f; background: rgba(241, 107, 63, 0.1); padding: 3px 8px; border-radius: 99px; width: fit-content; border: 1px solid rgba(241, 107, 63, 0.3); margin-top: 4px;'>
                                                👥 Capacity: {$record->seating_capacity}
                                            </span>
                                        </div>
                                    ");
                                }),
                        ]),
                        Tables\Columns\IconColumn::make('is_active')
                            ->boolean()
                            ->grow(false),
                    ]),

                    ImageColumn::make('qr_path')
                        ->label('QR')
                        ->disk('public')
                        ->height(120)
                        ->width('100%')
                        ->extraImgAttributes([
                            'style' => 'object-fit: contain; margin-top: 1rem; margin-bottom: 0.5rem; filter: drop-shadow(0 4px 6px rgba(0,0,0,0.1)); border: 1.5px solid #000; border-radius: 8px; background: white;',
                        ])
                        ->visibility('public'),
                ])->space(3),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->button()
                    ->visible(fn() => in_array(auth()->user()->role->name, ['restaurant_admin', 'branch_admin', 'manager'])),

                Tables\Actions\DeleteAction::make()
                    ->iconButton()
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn() => in_array(auth()->user()->role->name, ['restaurant_admin', 'branch_admin', 'manager']))
                    ->before(function ($record) {
                        if ($record->qr_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($record->qr_path)) {
                            \Illuminate\Support\Facades\Storage::disk('public')->delete($record->qr_path);
                        }

                        $record->update([
                            'qr_token' => null,
                            'qr_path' => null,
                            'is_active' => false,
                        ]);
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn() => in_array(auth()->user()->role->name, ['restaurant_admin', 'branch_admin', 'manager']))
                        ->before(function (\Illuminate\Database\Eloquent\Collection $records) {
                            foreach ($records as $record) {
                                if ($record->qr_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($record->qr_path)) {
                                    \Illuminate\Support\Facades\Storage::disk('public')->delete($record->qr_path);
                                }
                                $record->update([
                                    'qr_token' => null,
                                    'qr_path' => null,
                                    'is_active' => false,
                                ]);
                            }
                        }),
                ]),
            ])
            ->headerActions([
                Tables\Actions\Action::make('generateTables')
                    ->label('Generate Tables')
                    ->icon('heroicon-o-qr-code')
                    ->color('primary')
                    ->disabled(function () {
                        $info = static::getTableLimitInfo();
                        return $info['isLimitReached'];
                    })
                    ->tooltip(function () {
                        $info = static::getTableLimitInfo();
                        if ($info['isLimitReached']) {
                            return "Table limit ({$info['limit']}) reached. Please contact {$info['contactPerson']} to increase limits.";
                        }
                        return null;
                    })
                    ->form(function () {
                        $info = static::getTableLimitInfo();
                        $limit = $info['limit'];
                        $remaining = $info['remaining'];

                        $tablesInput = \Filament\Forms\Components\TextInput::make('total_tables')
                            ->numeric()
                            ->minValue(1)
                            ->required();

                        if ($limit > 0) {
                            $tablesInput->maxValue($remaining)
                                ->helperText("You can generate up to {$remaining} more table(s) based on your limit of {$limit}. Contact {$info['contactPerson']} to increase.");
                        }

                        return [
                            $tablesInput,
                            \Filament\Forms\Components\TextInput::make('seating_capacity')->label('Seating Capacity Per Table')->numeric()->default(1),
                        ];
                    })
                    ->action(function (array $data) {
                        $info = static::getTableLimitInfo();
                        $user = auth()->user();
                        $restaurant = $user->restaurant;

                        if ($info['limit'] > 0) {
                            if (($info['currentCount'] + $data['total_tables']) > $info['limit']) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Limit Exceeded')
                                    ->body("You only have space for {$info['remaining']} more table(s). Please contact {$info['contactPerson']} to increase your limit.")
                                    ->danger()
                                    ->send();
                                return;
                            }
                        }

                        $branchId = $info['branchId'];

                        $lastTableQuery = \App\Models\RestaurantTable::withTrashed()
                            ->where('restaurant_id', $restaurant->id);

                        if ($branchId) {
                            $lastTableQuery->where('branch_id', $branchId);
                        } else {
                            $lastTableQuery->whereNull('branch_id');
                        }

                        $lastTableRecord = $lastTableQuery->orderByDesc('id')->first();

                        $lastNumber = 0;
                        if ($lastTableRecord && preg_match('/(\d+)$/', $lastTableRecord->table_number, $matches)) {
                            $lastNumber = (int) $matches[1];
                        } else {
                            $lastNumber = $lastTableQuery->count();
                        }

                        $qrService = app(\App\Services\Restaurant\QrCodeService::class);

                        for ($i = 1; $i <= $data['total_tables']; $i++) {
                            $nextNumber = $lastNumber + $i;

                            // 🌟 ONLY 01, 02 (WITHOUT 'T-') SAVED IN DB
                            $formattedTableNumber = sprintf('%02d', $nextNumber);

                            $table = \App\Models\RestaurantTable::create([
                                'restaurant_id' => $restaurant->id,
                                'branch_id' => $branchId,
                                'table_number' => $formattedTableNumber,
                                'seating_capacity' => $data['seating_capacity'],
                            ]);
                            $qrService->generate($table);
                        }

                        \Filament\Notifications\Notification::make()
                            ->title('Tables Generated')
                            ->body("{$data['total_tables']} tables have been generated successfully.")
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('download_pdf_qr')
                    ->label('Edit layout & Download QRs as PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('info')
                    ->outlined()
                    ->modalWidth('5xl')
                    ->modalHeading('Design & Download PDF QRs')
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->modalSubmitActionLabel('Generate & Download PDF')
                    ->form(function () {
                        return [
                            \Filament\Forms\Components\Grid::make(12)
                                ->schema([
                                    \Filament\Forms\Components\Group::make()
                                        ->columnSpan(['default' => 12, 'lg' => 7])
                                        ->schema([
                                            \Filament\Forms\Components\Section::make('Background Setup')
                                                ->schema([
                                                    \Filament\Forms\Components\Radio::make('bg_type')
                                                        ->label('Background Type')
                                                        ->options(['image' => 'Background Image', 'color' => 'Solid Color'])
                                                        ->default('image')
                                                        ->inline()
                                                        ->live(),

                                                    \Filament\Forms\Components\FileUpload::make('bg_image')
                                                        ->label('Upload Background')
                                                        ->helperText('Leave empty to use the default app background (Max size: 5 MB)')
                                                        ->image()
                                                        ->maxSize(5120)
                                                        ->directory('qr_backgrounds')
                                                        ->live()
                                                        ->visible(fn(\Filament\Forms\Get $get) => $get('bg_type') === 'image'),

                                                    \Filament\Forms\Components\ColorPicker::make('bg_color')
                                                        ->label('Solid Color')
                                                        ->default('#E2F0CB')
                                                        ->live()
                                                        ->visible(fn(\Filament\Forms\Get $get) => $get('bg_type') === 'color'),
                                                ])->columns(1),

                                            \Filament\Forms\Components\Section::make('Color Customization')
                                                ->schema([
                                                    \Filament\Forms\Components\ColorPicker::make('name_color')->label('Restaurant Name')->default('#9A3B2A')->live(),
                                                    \Filament\Forms\Components\ColorPicker::make('tagline_color')->label('Tagline Text Color')->default('#1F2937')->live(),
                                                    \Filament\Forms\Components\ColorPicker::make('table_color')->label('Table Number')->default('#32402A')->live(),
                                                    \Filament\Forms\Components\ColorPicker::make('subtitle_color')->label('Subtitles & Labels')->default('#4B5320')->live(),
                                                    \Filament\Forms\Components\ColorPicker::make('accent_color')->label('Divider Lines & Borders')->default('#E47A33')->live(),
                                                    \Filament\Forms\Components\ColorPicker::make('pill_bg_color')->label('Scan Pill Background')->default('#B85C4A')->live(),
                                                ])->columns(2),

                                            \Filament\Forms\Components\Section::make('Tagline Typography & Visibility')
                                                ->schema([
                                                    \Filament\Forms\Components\Select::make('tagline_size')
                                                        ->label('Tagline Font Size')
                                                        ->options([
                                                            '11px' => 'Small (11px)',
                                                            '13px' => 'Medium (13px)',
                                                            '14px' => 'Large (14px) — Recommended',
                                                            '16px' => 'Extra Large (16px)',
                                                            '18px' => 'Jumbo (18px)',
                                                        ])
                                                        ->default('14px')
                                                        ->live(),

                                                    \Filament\Forms\Components\Select::make('tagline_weight')
                                                        ->label('Tagline Style & Weight')
                                                        ->options([
                                                            'bold' => 'Bold (Recommended for visibility)',
                                                            'semibold' => 'Semi-Bold',
                                                            'normal' => 'Regular',
                                                            'italic_bold' => 'Bold Italic',
                                                            'italic' => 'Italic',
                                                        ])
                                                        ->default('bold')
                                                        ->live(),
                                                ])->columns(2),
                                        ]),

                                    \Filament\Forms\Components\Group::make()
                                        ->columnSpan(['default' => 12, 'lg' => 5])
                                        ->extraAttributes(['class' => 'lg:sticky lg:top-4'])
                                        ->schema([
                                            \Filament\Forms\Components\Placeholder::make('pdf_preview')
                                                ->label('Live Design Preview')
                                                ->content(function (\Filament\Forms\Get $get) {
                                                    $user = auth()->user();
                                                    $restaurant = $user->restaurant ?? ($user->restaurant_id ? \App\Models\Restaurant::find($user->restaurant_id) : \App\Models\Restaurant::first());
                                                    $branch = null;
                                                    if ($user->isBranchAdmin() || $user->isManager()) {
                                                        $branch = $user->branch_id ? \App\Models\Branch::find($user->branch_id) : null;
                                                    }

                                                    $bgType = $get('bg_type') ?? 'image';
                                                    $bgImage = $get('bg_image');
                                                    $bgColor = $get('bg_color') ?? '#E2F0CB';

                                                    $nameColor = $get('name_color') ?? '#9A3B2A';
                                                    $taglineColor = $get('tagline_color') ?? '#1F2937';
                                                    $taglineSize = $get('tagline_size') ?? '14px';
                                                    $taglineWeightChoice = $get('tagline_weight') ?? 'bold';
                                                    $tableColor = $get('table_color') ?? '#32402A';
                                                    $subtitleColor = $get('subtitle_color') ?? '#4B5320';
                                                    $accentColor = $get('accent_color') ?? '#E47A33';
                                                    $pillBgColor = $get('pill_bg_color') ?? '#B85C4A';

                                                    $fontWeight = match($taglineWeightChoice) {
                                                        'bold', 'italic_bold' => 'bold',
                                                        'semibold' => '600',
                                                        default => 'normal',
                                                    };
                                                    $fontStyle = match($taglineWeightChoice) {
                                                        'italic', 'italic_bold' => 'italic',
                                                        default => 'normal',
                                                    };

                                                    $bgStyle = '';
                                                    if ($bgType === 'image') {
                                                        $url = asset('images/b.png');

                                                        if (!empty($bgImage)) {
                                                            $file = is_array($bgImage) ? reset($bgImage) : $bgImage;

                                                            if ($file instanceof TemporaryUploadedFile) {
                                                                try {
                                                                    $url = $file->temporaryUrl();
                                                                } catch (\Exception $e) {
                                                                    $url = 'data:' . $file->getClientMimeType() . ';base64,' . base64_encode(file_get_contents($file->getRealPath()));
                                                                }
                                                            } elseif (is_string($file)) {
                                                                $url = Storage::disk('public')->url($file);
                                                            }
                                                        }
                                                        $bgStyle = "background-image: url('{$url}'); background-size: cover; background-position: center;";
                                                    } else {
                                                        $bgStyle = "background-color: {$bgColor};";
                                                    }

                                                    $restName = $branch ? strtoupper($branch->name) : strtoupper($restaurant->name ?? 'RESTAURANT');
                                                    $tagline = ($branch && !empty($branch->tagline)) ? $branch->tagline : ($restaurant->tagline ?? '');
                                                    $taglineHtml = $tagline ? "<div style='font-size: {$taglineSize}; font-weight: {$fontWeight}; font-style: {$fontStyle}; color: {$taglineColor}; margin: 4px auto 2px auto; line-height: 1.3; letter-spacing: 0.5px; text-shadow: 0 1px 1px rgba(255,255,255,0.8);'>" . htmlspecialchars($tagline) . "</div>" : "";
                                                    $logoPath = ($branch && $branch->logo_path) ? $branch->logo_path : ($restaurant->logo_path ?? null);
                                                    $logoUrl = ($logoPath && Storage::disk('public')->exists($logoPath))
                                                        ? Storage::disk('public')->url($logoPath)
                                                        : asset('images/ann-sathi.png');

                                                    $logoHtml = "<img src='{$logoUrl}' style='max-width: 50px; max-height: 50px; object-fit: contain; display: block; margin: 0 auto 5px auto;' />";

                                                    return new HtmlString("
                                                        <div style='width: 100%; max-width: 300px; height: 460px; border: 1px dashed #999; padding: 8px; margin: 0 auto; box-sizing: border-box;'>
                                                            <div style='width: 100%; height: 100%; border-radius: 12px; padding: 8px; text-align: center; box-sizing: border-box; {$bgStyle} box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); overflow: hidden;'>
                                                                {$logoHtml}
                                                                <div style='font-family: Times, serif; font-size: 20px; font-weight: bold; color: {$nameColor}; text-transform: uppercase; letter-spacing: 1px;'>{$restName}</div>
                                                                {$taglineHtml}
                                                                <div style='border-top: 3px solid {$accentColor}; width: 40px; margin: 8px auto;'></div>
                                                                <div style='font-size: 9px; color: {$subtitleColor}; font-weight: bold; letter-spacing: 1px;'>EXQUISITE DINING EXPERIENCE</div>
                                                                
                                                                <div style='display: flex; justify-content: center; align-items: center; margin-top: 10px; margin-bottom: 8px;'>
                                                                    <div style='border-top: 4px solid {$accentColor}; border-left: 4px solid {$accentColor}; width: 20px; height: 20px; position: absolute; transform: translate(-65px, -65px);'></div>
                                                                    <div style='border-bottom: 4px solid {$accentColor}; border-right: 4px solid {$accentColor}; width: 20px; height: 20px; position: absolute; transform: translate(65px, 65px);'></div>
                                                                    
                                                                    <div style='background: white; padding: 6px; border-radius: 10px; border: 2px solid #8B5CF6; z-index: 10;'>
                                                                        <img src='https://api.qrserver.com/v1/create-qr-code/?size=130x130&data=LivePreview' style='width: 120px; height: 120px; display: block;' />
                                                                    </div>
                                                                </div>
                                                                
                                                                <div style='margin-top: 8px;'>
                                                                    <span style='background-color: {$pillBgColor}; color: white; padding: 6px 20px; border-radius: 16px; font-size: 10px; font-weight: bold; letter-spacing: 1px;'>SCAN TO MENU</span>
                                                                </div>
                                                                
                                                                <div style='margin-top: 8px; font-size: 9px; color: {$subtitleColor}; font-weight: bold; letter-spacing: 0.5px;'>YOUR LOCATION</div>
                                                                <div style='font-family: Times, serif; font-size: 28px; font-style: italic; font-weight: bold; color: {$tableColor}; margin-top: 2px;'>Table 01</div>
                                                            </div>
                                                        </div>
                                                    ");
                                                }),
                                        ]),
                                ]),
                        ];
                    })
                    ->action(function (array $data) {
                        ini_set('memory_limit', '1024M');
                        set_time_limit(300);

                        $user = auth()->user();
                        $restaurant = $user->restaurant ?? ($user->restaurant_id ? \App\Models\Restaurant::find($user->restaurant_id) : \App\Models\Restaurant::first());
                        $branchId = ($user->isBranchAdmin() || $user->isManager()) ? $user->branch_id : null;

                        $query = \App\Models\RestaurantTable::where('restaurant_id', $restaurant?->id ?? 1);
                        if ($branchId) {
                            $query->where('branch_id', $branchId);
                        } else {
                            $query->whereNull('branch_id');
                        }
                        $tables = $query->get();

                        $bgType = $data['bg_type'] ?? 'image';
                        $bgColor = $data['bg_color'] ?? '#E2F0CB';
                        $bgImage = $data['bg_image'] ?? null;

                        $nameColor = $data['name_color'] ?? '#9A3B2A';
                        $taglineColor = $data['tagline_color'] ?? '#1F2937';
                        $taglineSize = $data['tagline_size'] ?? '14px';
                        $taglineWeightChoice = $data['tagline_weight'] ?? 'bold';
                        $tableColor = $data['table_color'] ?? '#32402A';
                        $subtitleColor = $data['subtitle_color'] ?? '#4B5320';
                        $accentColor = $data['accent_color'] ?? '#E47A33';
                        $pillBgColor = $data['pill_bg_color'] ?? '#B85C4A';

                        $fontWeight = match($taglineWeightChoice) {
                            'bold', 'italic_bold' => 'bold',
                            'semibold' => '600',
                            default => 'normal',
                        };
                        $fontStyle = match($taglineWeightChoice) {
                            'italic', 'italic_bold' => 'italic',
                            default => 'normal',
                        };

                        $cardBackgroundStyle = '';
                        $cardBgImgHtml = '';
                        if ($bgType === 'image') {
                            if (!empty($bgImage)) {
                                $path = is_array($bgImage) ? reset($bgImage) : $bgImage;
                                $bgImagePath = Storage::disk('public')->path($path);
                            } else {
                                $bgImagePath = public_path('images/b.png');
                            }

                            if (file_exists($bgImagePath)) {
                                $bgData = file_get_contents($bgImagePath);
                                $mime = mime_content_type($bgImagePath);
                                $bgBase64 = 'data:' . $mime . ';base64,' . base64_encode($bgData);

                                // Render via <img> instead of CSS background-image so DomPDF embeds full native resolution (background-image downsamples to 96 DPI)
                                $bgImgStyle = 'position: absolute; top: 0; left: 0; width: 100%; height: 100%; z-index: 0;';
                                $imgSize = @getimagesize($bgImagePath);
                                if ($imgSize && !empty($imgSize[0]) && !empty($imgSize[1])) {
                                    $cardRatio = 86.5 / 122.0;
                                    $imgRatio = $imgSize[0] / $imgSize[1];
                                    if ($imgRatio > $cardRatio) {
                                        $pctW = round(($imgRatio / $cardRatio) * 100, 2);
                                        $leftPct = round(-(($pctW - 100) / 2), 2);
                                        $bgImgStyle = "position: absolute; top: 0; left: {$leftPct}%; width: {$pctW}%; height: 100%; z-index: 0;";
                                    } else {
                                        $pctH = round(($cardRatio / $imgRatio) * 100, 2);
                                        $topPct = round(-(($pctH - 100) / 2), 2);
                                        $bgImgStyle = "position: absolute; left: 0; top: {$topPct}%; width: 100%; height: {$pctH}%; z-index: 0;";
                                    }
                                }
                                $cardBgImgHtml = '<img src="' . $bgBase64 . '" style="' . $bgImgStyle . '" />';
                            }
                        } else {
                            $cardBackgroundStyle = 'background-color: ' . $bgColor . ';';
                        }

                        $user = auth()->user();
                        $branch = null;
                        if ($user->isBranchAdmin() || $user->isManager()) {
                            $branch = $user->branch_id ? \App\Models\Branch::find($user->branch_id) : null;
                        } elseif ($tables->first() && $tables->first()->branch_id) {
                            $branch = \App\Models\Branch::find($tables->first()->branch_id);
                        }

                        $restaurantName = $branch ? strtoupper($branch->name) : strtoupper($restaurant->name ?? 'RESTAURANT');
                        $tagline = ($branch && !empty($branch->tagline)) ? $branch->tagline : ($restaurant->tagline ?? '');
                        $taglineHtml = $tagline ? '<div class="tagline">' . htmlspecialchars($tagline) . '</div>' : '';
                        $logoPath = ($branch && $branch->logo_path) ? $branch->logo_path : ($restaurant->logo_path ?? null);
                        $logoFullPath = null;

                        if ($logoPath) {
                            $candidateLogoPath = Storage::disk('public')->path($logoPath);
                            if (file_exists($candidateLogoPath)) {
                                $logoFullPath = $candidateLogoPath;
                            }
                        }

                        if (!$logoFullPath) {
                            $defaultLogoPath = public_path('images/ann-sathi.png');
                            if (file_exists($defaultLogoPath)) {
                                $logoFullPath = $defaultLogoPath;
                            }
                        }

                        $logoBase64 = '';
                        if ($logoFullPath) {
                            $mime = mime_content_type($logoFullPath);
                            $logoData = file_get_contents($logoFullPath);
                            $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode($logoData);
                        }

                        $logoHtml = $logoBase64 ? '<img src="' . $logoBase64 . '" style="max-width: 50px; max-height: 50px; object-fit: contain; margin-bottom: 5px;" />' : '';

                        // CSS aur Layout - Height guaranteed small enough ki 1 page pe 4 fit hon!
                        $html = '<!DOCTYPE html><html><head><style>
                            @page { margin: 10mm; size: A4 portrait; }
                            body { margin: 0; padding: 0; background-color: #ffffff; font-family: "Helvetica", "Arial", sans-serif; }
                            .page-table { width: 100%; border-collapse: collapse; table-layout: fixed; page-break-after: always; margin: 0; padding: 0; }
                            .page-table:last-child { page-break-after: auto; }
                            .quadrant { width: 50%; height: 130mm; padding: 4mm; vertical-align: top; border: 1px dashed #999; box-sizing: border-box; }
                            .card { border-radius: 12px; width: 100%; height: 122mm; box-sizing: border-box; text-align: center; ' . $cardBackgroundStyle . ' overflow: hidden; position: relative; }
                            .content-wrapper { position: relative; z-index: 2; background-color: transparent; width: 100%; height: 100%; padding-top: 8px; box-sizing: border-box; }
                            .title { font-family: "Times", serif; font-size: 20px; font-weight: bold; color: ' . $nameColor . '; margin: 0; text-transform: uppercase; letter-spacing: 1px; }
                            .tagline { font-size: ' . $taglineSize . '; font-weight: ' . $fontWeight . '; font-style: ' . $fontStyle . '; color: ' . $taglineColor . '; margin: 4px 10px 2px 10px; line-height: 1.3; letter-spacing: 0.5px; }
                            .orange-line { border-top: 3px solid ' . $accentColor . '; width: 40px; margin: 6px auto; } 
                            .subtitle { font-size: 9px; color: ' . $subtitleColor . '; font-weight: bold; letter-spacing: 1.5px; margin-bottom: 8px; }
                            .qr-bracket-table { margin: 0 auto 8px auto; border-collapse: collapse; }
                            .qr-bracket-table td { padding: 0; }
                            .br-tl { border-top: 4px solid ' . $accentColor . '; border-left: 4px solid ' . $accentColor . '; width: 20px; height: 20px; }
                            .br-br { border-bottom: 4px solid ' . $accentColor . '; border-right: 4px solid ' . $accentColor . '; width: 20px; height: 20px; }
                            .qr-img { width: 130px; height: 130px; border: 2px solid #8B5CF6; border-radius: 10px; padding: 6px; background-color: #ffffff; display: block; margin: 5px; }
                            .btn-wrapper { margin-bottom: 8px; } 
                            .scan-pill { background-color: ' . $pillBgColor . '; color: #ffffff; padding: 6px 20px; border-radius: 16px; font-size: 10px; font-weight: bold; display: inline-block; letter-spacing: 1px;}
                            .loc-label { font-size: 9px; color: ' . $subtitleColor . '; font-weight: bold; margin-bottom: 2px; letter-spacing: 0.5px; } 
                            .table-number { font-family: "Times", serif; font-size: 28px; font-style: italic; font-weight: bold; color: ' . $tableColor . '; margin: 0; }
                        </style></head><body>';

                        $pages = $tables->chunk(4);

                        foreach ($pages as $pageItems) {
                            $html .= '<table class="page-table">';
                            $rows = $pageItems->chunk(2);

                            foreach ($rows as $rowItems) {
                                $html .= '<tr>';
                                foreach ($rowItems as $table) {
                                    $imagePath = storage_path('app/public/' . $table->qr_path);
                                    $qrBase64 = '';

                                    if ($table->qr_path && file_exists($imagePath)) {
                                        $svgData = file_get_contents($imagePath);
                                        $qrBase64 = 'data:image/svg+xml;base64,' . base64_encode($svgData);
                                    }

                                    // 🌟 Clean up the table number for PDF Print
                                    $cleanNum = str_replace(['Table-', 'Table - ', 'Table ', 'T-', 't-'], '', $table->table_number);
                                    $finalNum = is_numeric(trim($cleanNum)) ? sprintf('%02d', trim($cleanNum)) : trim($cleanNum);

                                    $html .= '<td class="quadrant"><div class="card">' . $cardBgImgHtml . '<div class="content-wrapper">
                                        ' . $logoHtml . '
                                        <div class="title">' . $restaurantName . '</div>
                                        ' . $taglineHtml . '
                                        <div class="orange-line"></div><div class="subtitle">EXQUISITE DINING EXPERIENCE</div>
                                        <table class="qr-bracket-table"><tr><td class="br-tl"></td><td></td><td></td></tr><tr><td></td><td><img src="' . $qrBase64 . '" class="qr-img" /></td><td></td></tr><tr><td></td><td></td><td class="br-br"></td></tr></table>
                                        <div class="btn-wrapper"><div class="scan-pill">SCAN TO MENU</div></div>
                                        <div class="loc-label">YOUR LOCATION</div><div class="table-number">Table ' . $finalNum . '</div>
                                        </div></div></td>';
                                }

                                if ($rowItems->count() == 1) {
                                    $html .= '<td class="quadrant"><div class="card" style="background: transparent; border: none; box-shadow: none;">&nbsp;</div></td>';
                                }
                                $html .= '</tr>';
                            }

                            if ($rows->count() == 1) {
                                $html .= '<tr>
                                    <td class="quadrant"><div class="card" style="background: transparent; border: none; box-shadow: none;">&nbsp;</div></td>
                                    <td class="quadrant"><div class="card" style="background: transparent; border: none; box-shadow: none;">&nbsp;</div></td>
                                </tr>';
                            }
                            $html .= '</table>';
                        }

                        $html .= '</body></html>';

                        if (class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
                            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
                                ->setPaper('a4', 'portrait')
                                ->setWarnings(false);

                            return response()->streamDownload(function () use ($pdf) {
                                echo $pdf->output();
                            }, 'Restaurant_QRs.pdf');
                        } else {
                            \Filament\Notifications\Notification::make()
                                ->title('PDF Library Missing')
                                ->danger()
                                ->send();
                        }
                    }),

                Tables\Actions\Action::make('delete_all_qr')
                    ->label('Delete All QRs')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->outlined()
                    ->requiresConfirmation()
                    ->modalHeading('Delete All Tables & QRs')
                    ->modalDescription('Are you sure you want to delete all tables and their QR codes? They will be softly deleted and old QR prints will be invalidated.')
                    ->modalSubmitActionLabel('Yes, delete them all')
                    ->action(function () {
                        $user = auth()->user();
                        $restaurant = $user->restaurant;
                        $branchId = ($user->isBranchAdmin() || $user->isManager()) ? $user->branch_id : null;

                        $query = \App\Models\RestaurantTable::where('restaurant_id', $restaurant->id);
                        if ($branchId) {
                            $query->where('branch_id', $branchId);
                        } else {
                            $query->whereNull('branch_id');
                        }

                        $tables = $query->get();
                        foreach ($tables as $table) {
                            if ($table->qr_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($table->qr_path)) {
                                \Illuminate\Support\Facades\Storage::disk('public')->delete($table->qr_path);
                            }

                            $table->update([
                                'qr_token' => null,
                                'qr_path' => null,
                                'is_active' => false,
                            ]);

                            $table->delete();
                        }

                        \Filament\Notifications\Notification::make()
                            ->title('All tables and QR codes deleted successfully.')
                            ->success()
                            ->send();
                    })
                    ->visible(fn() => in_array(auth()->user()->role->name, ['restaurant_admin', 'branch_admin'])),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRestaurantTables::route('/'),
            'edit' => Pages\EditRestaurantTable::route('/{record}/edit'),
        ];
    }
}