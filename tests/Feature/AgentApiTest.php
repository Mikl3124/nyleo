<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Dossier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    use RefreshDatabase;

    private function dossier(): Dossier
    {
        $client = Client::create(['last_name' => 'Rivet', 'first_name' => 'Martial', 'email' => 'r@example.com',
            'address' => '34 rue de Maisons Neuves', 'postal_code' => '87300', 'city' => 'Bellac']);

        return Dossier::create(['client_id' => $client->id, 'title' => 'Véranda', 'procedure' => 'DP',
            'site_address' => '34 rue de Maisons Neuves', 'site_postal_code' => '87300', 'site_city' => 'Bellac']);
    }

    private function api(): static
    {
        config(['services.agent.token' => 'secret-token']);

        return $this->withToken('secret-token');
    }

    public function test_api_does_not_exist_without_configured_token(): void
    {
        config(['services.agent.token' => null]);
        $this->getJson('/api/agent/dossiers')->assertNotFound();
    }

    public function test_api_refuses_a_missing_or_wrong_token(): void
    {
        config(['services.agent.token' => 'secret-token']);
        $this->getJson('/api/agent/dossiers')->assertUnauthorized();
        $this->withToken('autre')->getJson('/api/agent/dossiers')->assertUnauthorized();
    }

    public function test_it_lists_and_searches_dossiers(): void
    {
        $d = $this->dossier();
        $this->api()->getJson('/api/agent/dossiers?q=Bellac')->assertOk()
            ->assertJsonPath('dossiers.0.reference', $d->reference)->assertJsonPath('dossiers.0.client', 'Martial Rivet');
        $this->api()->getJson('/api/agent/dossiers?q=Inconnu')->assertOk()->assertJsonCount(0, 'dossiers');
        $this->api()->getJson('/api/agent/')->assertOk()->assertJsonPath('statuts.depose', 'Déposé en mairie');
    }

    public function test_it_shows_a_full_dossier_by_id_or_reference_with_what_is_missing(): void
    {
        $d = $this->dossier();
        $this->api()->getJson("/api/agent/dossiers/{$d->id}")->assertOk()
            ->assertJsonPath('reference', $d->reference)->assertJsonPath('client.last_name', 'Rivet')
            ->assertJsonPath('client.naissance_connue', false)
            ->assertJsonFragment(['manque_pour_depot' => [
                'date de naissance du client', 'lieu de naissance du client', 'références cadastrales', 'surface du terrain',
                'nature ou description des travaux', 'emprise au sol (cerfa.emprise_avant / emprise_creee)',
                'surface de plancher (cerfa.surface_plancher_avant / surface_plancher_creee)', 'plans',
            ]]);
        $this->api()->getJson("/api/agent/dossiers/{$d->reference}")->assertOk()->assertJsonPath('id', $d->id);
        $this->api()->getJson('/api/agent/dossiers/N1999-001')->assertNotFound();
    }

    public function test_it_updates_dossier_and_client_and_merges_cerfa_data(): void
    {
        $d = $this->dossier();
        $this->api()->patchJson("/api/agent/dossiers/{$d->id}", [
            'cadastre_section' => 'AO', 'cadastre_number' => '3, 111', 'land_area' => 921, 'nature' => 'Véranda',
            'cerfa' => ['emprise_creee' => 0, 'surface_plancher_creee' => 17],
        ])->assertOk()->assertJsonPath('cerfa.surface_plancher_creee', 17);
        $this->api()->patchJson("/api/agent/dossiers/{$d->id}", ['cerfa' => ['stationnement_avant' => 2, 'emprise_creee' => null]])
            ->assertOk()->assertJsonPath('cerfa.surface_plancher_creee', 17)->assertJsonPath('cerfa.stationnement_avant', 2)
            ->assertJsonMissingPath('cerfa.emprise_creee');
        $this->api()->patchJson("/api/agent/dossiers/{$d->id}", ['status' => 'nimporte'])->assertUnprocessable();
        $this->api()->patchJson("/api/agent/dossiers/{$d->id}", ['reference' => 'X'])->assertUnprocessable();

        $this->api()->patchJson("/api/agent/clients/{$d->client_id}", ['birth_date' => '1962-06-04', 'birth_place' => 'Saint-Junien (87)'])
            ->assertOk()->assertJsonPath('birth_date', '1962-06-04')->assertJsonPath('naissance_connue', true);

        $this->assertSame('AO', $d->fresh()->cadastre_section);
        $this->assertDatabaseHas('dossier_events', ['dossier_id' => $d->id, 'type' => 'assistant']);
    }

    public function test_deposit_is_recorded_without_emailing_the_client_by_default(): void
    {
        Notification::fake();
        $d = $this->dossier();
        $this->api()->postJson("/api/agent/dossiers/{$d->id}/depot", [
            'date' => '2026-11-29', 'numero' => 'puu_1_087011', 'canal' => 'Portail SIRAP', 'portail' => 'https://portail-usager.sirap.com/087011/connexion',
        ])->assertOk()->assertJsonPath('status', 'en_instruction')->assertJsonPath('deposit_number', 'puu_1_087011');

        Notification::assertNothingSent();
        $this->assertSame('2026-11-29', $d->fresh()->deposit_date->toDateString());
        $this->assertNotNull($d->fresh()->decision_due_date);
        $this->assertDatabaseHas('dossier_events', ['dossier_id' => $d->id, 'type' => 'depose', 'visible_to_client' => false]);
    }

    public function test_it_adds_a_note_and_a_document_then_downloads_it(): void
    {
        Storage::fake('local');
        $d = $this->dossier();
        $this->api()->postJson("/api/agent/dossiers/{$d->id}/notes", ['message' => 'Mairie appelée.'])->assertCreated();

        $id = $this->api()->post("/api/agent/dossiers/{$d->id}/documents", [
            'fichier' => UploadedFile::fake()->create('recepisse.pdf', 20, 'application/pdf'), 'categorie' => 'recepisse', 'nom' => 'Récépissé',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('visible_client', false)->json('id');

        $this->api()->get("/api/agent/documents/{$id}/fichier")->assertOk()->assertDownload('recepisse.pdf');
        $this->api()->getJson("/api/agent/dossiers/{$d->id}")->assertJsonPath('documents.0.categorie', 'recepisse');
    }
}
