<?php

namespace App\Filament\Resources\SavedReplies;

use App\Filament\Resources\SavedReplies\Pages\CreateSavedReply;
use App\Filament\Resources\SavedReplies\Pages\EditSavedReply;
use App\Filament\Resources\SavedReplies\Pages\ListSavedReplies;
use App\Filament\Resources\SavedReplies\Schemas\SavedReplyForm;
use App\Filament\Resources\SavedReplies\Tables\SavedRepliesTable;
use App\Models\SavedReply;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class SavedReplyResource extends Resource
{
    protected static ?string $model = SavedReply::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'Set up';

    protected static ?string $modelLabel = 'saved reply';

    protected static ?string $navigationLabel = 'Saved replies';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return SavedReplyForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SavedRepliesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSavedReplies::route('/'),
            'create' => CreateSavedReply::route('/create'),
            'edit' => EditSavedReply::route('/{record}/edit'),
        ];
    }
}
