<?php

namespace App\Filament\Resources\AiKnowledgeArticles;

use App\Enums\Entitlement;
use App\Filament\Concerns\RequiresEntitlement;
use App\Filament\Resources\AiKnowledgeArticles\Pages\CreateAiKnowledgeArticle;
use App\Filament\Resources\AiKnowledgeArticles\Pages\EditAiKnowledgeArticle;
use App\Filament\Resources\AiKnowledgeArticles\Pages\ListAiKnowledgeArticles;
use App\Filament\Resources\AiKnowledgeArticles\Pages\ViewAiKnowledgeArticle;
use App\Filament\Resources\AiKnowledgeArticles\Schemas\AiKnowledgeArticleForm;
use App\Filament\Resources\AiKnowledgeArticles\Tables\AiKnowledgeArticlesTable;
use App\Models\AiKnowledgeArticle;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class AiKnowledgeArticleResource extends Resource
{
    use RequiresEntitlement;

    protected static ?string $model = AiKnowledgeArticle::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'AI Assistant';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Knowledge Base';

    protected static ?string $modelLabel = 'knowledge article';

    /**
     * SaaS-3: the knowledge base feeds the AI assistant; without it in the plan, nothing could be
     * indexed. Existing documents are kept.
     */
    protected static function requiredEntitlement(): Entitlement
    {
        return Entitlement::AiAssistant;
    }

    public static function form(Schema $schema): Schema
    {
        return AiKnowledgeArticleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AiKnowledgeArticlesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiKnowledgeArticles::route('/'),
            'create' => CreateAiKnowledgeArticle::route('/create'),
            'view' => ViewAiKnowledgeArticle::route('/{record}'),
            'edit' => EditAiKnowledgeArticle::route('/{record}/edit'),
        ];
    }
}
