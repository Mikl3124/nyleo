<?php

namespace Tests\Feature;

use App\Enums\DocumentCategory;
use App\Enums\DossierStatus;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Dossiers\DossierResource;
use App\Filament\Resources\Dossiers\Pages\ListDossiers;
use App\Filament\Resources\Dossiers\Pages\ViewDossier;
use App\Mail\DocumentMail;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\Dossier;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Services\DocumentMailer;
use App\Services\DossierWorkflow;
use App\Services\InvoiceService;
use App\Support\EmailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Demande de modification notée par Mickaël, renvoi des plans modifiés avec la facture, liste « NOM Prénom - Ville ». */
class RevisedPlansTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->admin = User::factory()->create(['email' => 'mickael@example.com']);
        CompanySetting::current()->update([
            'company_name' => 'M-GREEN', 'iban' => 'FR76 1234', 'cheque_order' => 'M-GREEN',
            'quote_next_number' => 134, 'invoice_next_number' => 117, 'email' => 'mickael@nyleo.fr',
        ]);
        config(['mail.from.address' => 'mickael@nyleo.fr']);
    }

    /** Dossier avec devis signé et plans V1 ; $invoiced : la facture finale est émise (non réglée). */
    private function makeDossier(bool $invoiced = true): array
    {
        $client = Client::create(['first_name' => 'jean', 'last_name' => 'Martin', 'email' => 'jean@example.com', 'city' => 'Bergerac']);
        $dossier = Dossier::create(['client_id' => $client->id, 'title' => 'Véranda', 'procedure' => 'DP', 'nature' => 'veranda', 'site_city' => 'Périgueux']);
        $quote = Quote::create(['client_id' => $client->id, 'dossier_id' => $dossier->id, 'subject' => 'DP véranda']);
        $quote->lines()->create(['label' => 'Déclaration préalable', 'quantity' => 1, 'unit_price' => 400]);
        $quote->recalculate();
        $quote->forceFill(['status' => QuoteStatus::Signe])->save();

        $invoice = null;
        if ($invoiced) {
            $invoice = InvoiceService::createFinalFromQuote($quote->refresh());
            InvoiceService::issue($invoice, notify: false);
            $invoice->refresh();
        }
        Storage::disk('local')->put('dossiers/plan-v1.pdf', '%PDF v1');
        $plan = $dossier->documents()->create(['category' => DocumentCategory::Plan, 'name' => 'Plans DP', 'path' => 'dossiers/plan-v1.pdf', 'uploaded_by' => 'admin']);

        return [$dossier->refresh(), $plan, $invoice];
    }

    public function test_admin_records_a_change_request_without_writing_to_the_client(): void
    {
        [$dossier, $plan] = $this->makeDossier();
        $plan->forceFill(['requires_validation' => true, 'validated_at' => now()->subDay()])->save();
        $dossier->update(['status' => DossierStatus::PlansValides]);

        DossierWorkflow::adminRecordsChangeRequest($plan, ' Déplacer la porte côté jardin ');

        $plan->refresh();
        $this->assertTrue($plan->hasPendingChangeRequest());
        $this->assertSame('Déplacer la porte côté jardin', $plan->client_feedback);
        $this->assertSame(DossierStatus::PlansEnCours, $dossier->refresh()->status);
        $this->assertDatabaseHas('dossier_events', ['dossier_id' => $dossier->id, 'type' => 'modification_demandee', 'visible_to_client' => false]);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_change_request_after_deposit_keeps_the_status(): void
    {
        [$dossier, $plan] = $this->makeDossier();
        $dossier->update(['status' => DossierStatus::EnInstruction]);

        DossierWorkflow::adminRecordsChangeRequest($plan, 'La mairie veut une autre teinte');

        $this->assertSame(DossierStatus::EnInstruction, $dossier->refresh()->status);
        $this->assertTrue($plan->refresh()->hasPendingChangeRequest());
    }

    public function test_change_request_can_be_noted_from_the_dossier_page(): void
    {
        [$dossier, $plan] = $this->makeDossier();
        $this->actingAs($this->admin);

        Livewire::test(ViewDossier::class, ['record' => $dossier->id])
            ->assertActionVisible('changeRequest')
            ->assertActionVisible('resendPlans')
            ->callAction('changeRequest', ['feedback' => 'Toiture en bac acier'])
            ->assertHasNoActionErrors();

        $this->assertSame('Toiture en bac acier', $plan->refresh()->client_feedback);
        $this->assertNotNull($plan->change_requested_at);
    }

    public function test_revised_plans_template_mentions_the_invoice_and_payment(): void
    {
        [$dossier, , $invoice] = $this->makeDossier();

        $t = EmailTemplates::forRevisedPlans($dossier, $invoice);

        $this->assertSame('Plans DP Véranda modifiés + facture', $t['subject']);
        $this->assertStringContainsString("j'ai modifié les plans de votre déclaration préalable de travaux", $t['body']);
        $this->assertStringContainsString('bouton « Voir les plans »', $t['body']);
        $this->assertStringContainsString('facture '.$invoice->number, $t['body']);
        $this->assertStringContainsString('IBAN FR76 1234', $t['body']);

        $without = EmailTemplates::forRevisedPlans($dossier);
        $this->assertSame('Plans DP Véranda modifiés', $without['subject']);
        $this->assertStringNotContainsString('facture', $without['body']);
        $this->assertStringNotContainsString('{', $without['body']);
    }

    public function test_revised_plans_are_sent_with_the_unpaid_invoice_and_its_payment_button(): void
    {
        [$dossier, $v1, $invoice] = $this->makeDossier();
        DossierWorkflow::adminRecordsChangeRequest($v1, 'Déplacer la porte');
        Storage::disk('local')->put('email-attachments/tmp.pdf', '%PDF v2');

        DocumentMailer::sendRevisedPlans($dossier, EmailTemplates::forRevisedPlans($dossier, $invoice) + [
            'to' => 'jean@example.com', 'attach_pdf' => true, 'include_link' => true, 'invoice_id' => $invoice->id,
            'plans' => ['email-attachments/tmp.pdf'], 'plan_names' => ['email-attachments/tmp.pdf' => 'Plans véranda corrigés.pdf'],
        ]);

        $v2 = Document::where('dossier_id', $dossier->id)->where('version', 2)->firstOrFail();
        $this->assertSame('Plans véranda corrigés.pdf', $v2->original_name);
        $this->assertTrue((bool) $v2->visible_to_client);
        $this->assertFalse((bool) $v2->requires_validation);
        Storage::disk('local')->assertExists($v2->path);
        // La demande reste notée sur l'ancienne version (historique) ; le statut ne bouge pas sans validation demandée.
        $this->assertTrue($v1->refresh()->hasPendingChangeRequest());

        Mail::assertSent(DocumentMail::class, function (DocumentMail $m) use ($invoice) {
            $names = array_map(fn ($a) => $a->as, $m->attachments());

            // Facture non réglée : jointe, avec le bouton qui mène à la page de paiement ; plans en consultation seulement.
            return $m->hasTo('jean@example.com')
                && $names === ["Facture-{$invoice->number}.pdf"]
                && $m->buttonLabel === 'Consulter ma facture'
                && str_contains(urldecode((string) $m->buttonUrl), '/espace/factures/'.$invoice->id)
                && $m->payUrl === null
                && array_column($m->online, 'label') === ['Voir les plans'];
        });
        $this->assertDatabaseHas('dossier_events', ['dossier_id' => $dossier->id, 'type' => 'plans_envoyes', 'visible_to_client' => true]);
        $this->assertDatabaseHas('dossier_events', ['dossier_id' => $dossier->id, 'type' => 'email']);
        $this->assertNull(Invoice::find($invoice->id)->paid_at ?? null);
    }

    public function test_revised_plans_can_ask_for_a_new_validation(): void
    {
        [$dossier, $v1, $invoice] = $this->makeDossier();
        $dossier->update(['status' => DossierStatus::PlansEnCours]);
        $v1->forceFill(['requires_validation' => true, 'change_requested_at' => now(), 'client_feedback' => 'Autre porte'])->save();

        // Les plans corrigés ont remplacé le fichier de la V1 : on la renvoie, sans nouveau dépôt.
        DocumentMailer::sendRevisedPlans($dossier, EmailTemplates::forRevisedPlans($dossier, $invoice) + [
            'to' => 'jean@example.com', 'documents' => [$v1->id], 'invoice_id' => $invoice->id, 'ask_validation' => true,
        ]);

        $this->assertTrue($v1->refresh()->isAwaitingValidation());
        $this->assertSame(DossierStatus::PlansAValider, $dossier->refresh()->status);
        Mail::assertSent(DocumentMail::class, 1);
    }

    public function test_revised_plans_without_invoice_are_attached_when_downloadable(): void
    {
        [$dossier, $v1] = $this->makeDossier(invoiced: false);
        $dossier->update(['plans_unlocked_at' => now()]);

        DocumentMailer::sendRevisedPlans($dossier, EmailTemplates::forRevisedPlans($dossier) + ['to' => 'jean@example.com', 'documents' => [$v1->id]]);

        Mail::assertSent(DocumentMail::class, function (DocumentMail $m) use ($dossier) {
            return $m->buttonLabel === 'Voir mon dossier'
                && str_contains(urldecode((string) $m->buttonUrl), '/espace/dossiers/'.$dossier->id)
                && count($m->attachments()) === 1 && $m->online === [];
        });
    }

    public function test_revised_plans_need_plans_and_a_valid_address(): void
    {
        [$dossier, $v1] = $this->makeDossier();

        try {
            DocumentMailer::sendRevisedPlans($dossier, ['to' => 'jean@example.com', 'subject' => 'x', 'body' => 'y']);
            $this->fail('Envoi sans plans accepté');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('plans modifiés', $e->getMessage());
        }
        try {
            DocumentMailer::sendRevisedPlans($dossier, ['to' => 'pas-une-adresse', 'subject' => 'x', 'body' => 'y', 'documents' => [$v1->id], 'ask_validation' => true]);
            $this->fail('Adresse invalide acceptée');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('invalide', $e->getMessage());
        }

        Mail::assertNothingSent();
        $this->assertFalse((bool) $v1->refresh()->requires_validation);
    }

    public function test_dossier_list_shows_name_in_capitals_then_first_name_and_city(): void
    {
        [$dossier] = $this->makeDossier();
        $pro = Client::create(['type' => 'professionnel', 'company_name' => 'Sarl Dupont & fils', 'first_name' => 'Paul', 'last_name' => 'Dupont', 'email' => 'pro@example.com', 'city' => 'Sarlat']);
        $other = Dossier::create(['client_id' => $pro->id, 'title' => 'Hangar', 'procedure' => 'PC']);

        $this->assertSame(
            '<span class="nyleo-client"><strong>MARTIN</strong> Jean <span class="nyleo-client-city">- Périgueux</span></span>',
            DossierResource::clientCityHtml($dossier)->toHtml(),
        );
        // Société : pas de prénom, et la commune du client quand celle du projet n'est pas connue.
        $this->assertSame(
            '<span class="nyleo-client"><strong>SARL DUPONT &amp; FILS</strong> <span class="nyleo-client-city">- Sarlat</span></span>',
            DossierResource::clientCityHtml($other)->toHtml(),
        );

        $this->actingAs($this->admin);
        Livewire::test(ListDossiers::class)
            ->assertSee('MARTIN')->assertSee('Périgueux')->assertSee('Véranda')
            ->assertCanSeeTableRecords([$dossier, $other])
            ->searchTable('jean')
            ->assertCanSeeTableRecords([$dossier])->assertCanNotSeeTableRecords([$other])
            ->searchTable('dupont')
            ->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$dossier])
            ->searchTable('')
            ->sortTable('client_city')
            ->assertCanSeeTableRecords([$dossier, $other], inOrder: true);
    }

    public function test_replaced_plans_are_shown_greyed_out_and_can_no_longer_be_validated(): void
    {
        [$dossier, $v1] = $this->makeDossier();
        $v1->forceFill(['requires_validation' => true, 'visible_to_client' => true])->save();
        Storage::disk('local')->put('dossiers/plan-v2.pdf', '%PDF v2');
        $v2 = $dossier->documents()->create(['category' => DocumentCategory::Plan, 'name' => 'Plans DP', 'path' => 'dossiers/plan-v2.pdf', 'uploaded_by' => 'admin']);
        $v2->forceFill(['requires_validation' => true, 'visible_to_client' => true])->save();

        $this->assertTrue($v1->refresh()->isSuperseded());
        $this->assertFalse($v1->isClientActionable());
        $this->assertTrue($v2->refresh()->isClientActionable());

        $this->actingAs($dossier->client, 'client');
        $html = $this->get(route('portal.dossiers.show', $dossier))->assertOk()
            ->assertSee('Remplacés par la version 2')
            ->getContent();
        $this->assertSame(1, substr_count($html, 'vérifier vos plans</h2>'));
        $this->assertStringContainsString(route('portal.documents.validate', $v2), $html);
        $this->assertStringNotContainsString(route('portal.documents.validate', $v1).'"', $html);

        $this->post(route('portal.documents.validate', $v1))->assertForbidden();
        $this->post(route('portal.documents.change', $v1), ['feedback' => 'x'])->assertForbidden();
        $this->assertNull($v1->refresh()->validated_at);
    }

    public function test_client_list_shows_name_in_capitals_first(): void
    {
        [$dossier] = $this->makeDossier();
        $this->actingAs($this->admin);

        Livewire::test(\App\Filament\Resources\Clients\Pages\ListClients::class)
            ->assertSeeHtml('<span class="nyleo-client"><strong>MARTIN</strong> Jean</span>')
            ->sortTable('display_name')
            ->assertCanSeeTableRecords([$dossier->client])
            ->searchTable('martin')
            ->assertCanSeeTableRecords([$dossier->client]);
    }
}
