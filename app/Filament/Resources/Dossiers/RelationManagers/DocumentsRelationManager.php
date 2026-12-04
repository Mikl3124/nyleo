<?php

namespace App\Filament\Resources\Dossiers\RelationManagers;

use App\Enums\DocumentCategory;
use App\Models\Document;
use App\Services\DossierWorkflow;
use App\Services\PlanAccess;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    protected static ?string $title = 'Documents';

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('category')->label('Type')->options(DocumentCategory::options())->default('plan')->required(),
            TextInput::make('name')->label('Nom affiché')->required()->placeholder('Ex. Plans DP véranda'),
            FileUpload::make('path')->label('Fichier')->disk('local')
                ->directory(fn () => 'dossiers/'.$this->getOwnerRecord()->id)
                ->preserveFilenames()->maxSize(51200)->required()->columnSpanFull()
                ->storeFileNamesIn('original_name'),
            Toggle::make('visible_to_client')->label('Visible dans l\'espace client')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            // Un clic sur la ligne ouvre le fichier (le bouton « Télécharger » peut sortir de l'écran).
            ->recordUrl(fn (Document $r) => route('admin.documents.download', $r))
            ->openRecordUrlInNewTab()
            ->emptyStateHeading('Aucun document pour le moment')
            ->emptyStateDescription('Les photos envoyées par le client, les plans, le récépissé et l\'arrêté apparaîtront ici.')
            ->columns([
                TextColumn::make('name')->label('Document')->formatStateUsing(fn (Document $r) => $r->displayName())
                    ->description(fn (Document $r) => $r->client_feedback ? '« '.$r->client_feedback.' »' : null),
                TextColumn::make('category')->label('Type')->badge()->formatStateUsing(fn (DocumentCategory $state) => $state->label()),
                TextColumn::make('uploaded_by')->label('Ajouté par')->formatStateUsing(fn ($state) => $state === 'client' ? 'Client' : 'Toi'),
                IconColumn::make('visible_to_client')->label('Visible client')->boolean(),
                // Une modification demandée après la validation prime sur « Validé ».
                TextColumn::make('validation')->label('Validation')->state(fn (Document $r) => match (true) {
                    $r->hasPendingChangeRequest() => 'Modification demandée',
                    (bool) $r->validated_at => 'Validé le '.$r->validated_at->format('d/m'),
                    $r->requires_validation => 'En attente du client',
                    default => null,
                })->badge()->color(fn (Document $r) => $r->hasPendingChangeRequest() ? 'danger' : ($r->validated_at ? 'success' : 'warning')),
                TextColumn::make('access')->label('Accès client')->badge()
                    ->state(fn (Document $r) => $r->category === DocumentCategory::Plan && $r->uploaded_by !== 'client'
                        ? (PlanAccess::isProtected($r) ? 'Consultation seule' : 'Téléchargeable') : null)
                    ->color(fn ($state) => $state === 'Consultation seule' ? 'warning' : 'success')
                    ->tooltip(fn ($state) => $state === 'Consultation seule'
                        ? 'Le client voit les plans en ligne avec un filigrane. Téléchargement débloqué automatiquement quand la facture est réglée.' : null),
                TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i'),
            ])
            ->headerActions([
                // Geste commercial, partenaire qui règle autrement… : le client peut télécharger les plans sans attendre le paiement.
                Action::make('unlockPlans')->label('Débloquer le téléchargement des plans')->icon(Heroicon::OutlinedLockOpen)->color('gray')
                    ->visible(fn () => $this->hasPlans() && ! PlanAccess::unlocked($this->getOwnerRecord()))
                    ->requiresConfirmation()->modalHeading('Débloquer le téléchargement des plans ?')
                    ->modalDescription('Le client pourra télécharger les plans originaux, sans filigrane, même si la facture n\'est pas réglée. Il n\'est pas prévenu.')
                    ->action(function () {
                        $dossier = $this->getOwnerRecord();
                        $dossier->update(['plans_unlocked_at' => now()]);
                        $dossier->log('plans_debloques', 'Téléchargement des plans débloqué à la main', false);
                        Notification::make()->title('Plans téléchargeables par le client')->success()->send();
                    }),
                Action::make('lockPlans')->label('Rebloquer le téléchargement')->icon(Heroicon::OutlinedLockClosed)->color('gray')
                    ->visible(fn () => (bool) $this->getOwnerRecord()->plans_unlocked_at)
                    ->requiresConfirmation()
                    ->modalDescription('Les plans redeviennent consultables seulement, jusqu\'au règlement de la facture.')
                    ->action(function () {
                        $dossier = $this->getOwnerRecord();
                        $dossier->update(['plans_unlocked_at' => null]);
                        $dossier->log('plans_bloques', 'Téléchargement des plans rebloqué jusqu\'au règlement', false);
                    }),
                CreateAction::make()->label('Ajouter un document')
                    ->mutateDataUsing(fn (array $data) => $data + ['uploaded_by' => 'admin'])
                    ->after(fn (Document $record) => $record->dossier->log('document', "Document ajouté : {$record->displayName()}", $record->visible_to_client)),
            ])
            ->recordActions([
                Action::make('open')->label('Ouvrir')->icon(Heroicon::OutlinedEye)->color('primary')
                    ->url(fn (Document $r) => route('admin.documents.download', $r))->openUrlInNewTab(),
                Action::make('submit')->label('Envoyer pour validation')->icon(Heroicon::OutlinedPaperAirplane)->color('primary')
                    ->visible(fn (Document $r) => $r->category === DocumentCategory::Plan && ! $r->validated_at && ! $r->isAwaitingValidation())
                    ->schema([Textarea::make('message')->label('Message au client (facultatif)')->rows(2)])
                    ->modalDescription('Le client reçoit un e-mail et pourra valider les plans ou demander une modification en un clic. À la validation, la facture part automatiquement.')
                    ->action(function (Document $record, array $data) {
                        DossierWorkflow::submitPlans($record, $data['message'] ?? null);
                        Notification::make()->title('Plans envoyés au client')->success()->send();
                    }),
                // Demande reçue par téléphone ou par e-mail : notée ici, sans message au client.
                Action::make('changeRequest')->label('Modification demandée')->icon(Heroicon::OutlinedPencil)->color('gray')
                    ->visible(fn (Document $r) => $r->category === DocumentCategory::Plan && $r->uploaded_by !== 'client')
                    ->modalHeading('Noter une demande de modification')
                    ->modalDescription('Le client ne reçoit aucun message. Quand les plans sont corrigés, utilise « Renvoyer les plans modifiés » en haut du dossier.')
                    ->modalSubmitActionLabel('Enregistrer')
                    ->fillForm(fn (Document $r) => ['feedback' => $r->hasPendingChangeRequest() ? $r->client_feedback : null])
                    ->schema([Textarea::make('feedback')->label('Modification demandée')->rows(4)->required()->maxLength(3000)])
                    ->action(function (Document $record, array $data) {
                        DossierWorkflow::adminRecordsChangeRequest($record, $data['feedback']);
                        Notification::make()->title('Demande de modification notée')->success()->send();
                    }),
                Action::make('download')->label('Télécharger')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                    ->url(fn (Document $r) => route('admin.documents.download', [$r, 'telecharger' => 1])),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    private function hasPlans(): bool
    {
        return $this->getOwnerRecord()->documents()->where('category', DocumentCategory::Plan->value)->where('uploaded_by', '!=', 'client')->exists();
    }
}
