<?php

namespace App\Http\Controllers\Api;

use App\Enums\DocumentCategory;
use App\Enums\DossierStatus;
use App\Enums\Priority;
use App\Enums\Procedure;
use App\Enums\WaitingOn;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Document;
use App\Models\Dossier;
use App\Services\DossierWorkflow;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * API de l'assistant : tout ce qu'il faut pour préparer et suivre un dépôt en mairie
 * (client, terrain, projet, données du CERFA, documents, devis, factures, journal).
 */
class AgentController extends Controller
{
    /** Champs du dossier que l'assistant peut modifier. */
    private const DOSSIER_FIELDS = [
        'title' => 'string|max:255', 'nature' => 'nullable|string|max:255', 'description' => 'nullable|string',
        'site_same_as_client' => 'boolean', 'site_address' => 'nullable|string|max:255',
        'site_postal_code' => 'nullable|string|max:10', 'site_city' => 'nullable|string|max:255',
        'cadastre_section' => 'nullable|string|max:255', 'cadastre_number' => 'nullable|string|max:255',
        'land_area' => 'nullable|numeric|min:0', 'abf' => 'boolean', 'is_individual_house' => 'boolean',
        'deposit_date' => 'nullable|date', 'deposit_number' => 'nullable|string|max:255', 'deposit_channel' => 'nullable|string|max:255',
        'portal_url' => 'nullable|string|max:500', 'drive_url' => 'nullable|string|max:500',
        'instruction_started_at' => 'nullable|date', 'decision_due_date' => 'nullable|date', 'decision_date' => 'nullable|date',
        'follow_up_action' => 'nullable|string', 'waiting_on_details' => 'nullable|string', 'follow_up_at' => 'nullable|date',
        'missing_pieces' => 'nullable|string', 'internal_notes' => 'nullable|string',
    ];

    /** Champs de la fiche client que l'assistant peut compléter. */
    private const CLIENT_FIELDS = [
        'civility' => 'nullable|string|max:20', 'first_name' => 'nullable|string|max:255', 'last_name' => 'string|max:255',
        'company_name' => 'nullable|string|max:255', 'siret' => 'nullable|string|max:20', 'phone' => 'nullable|string|max:30',
        'address' => 'nullable|string|max:255', 'postal_code' => 'nullable|string|max:10', 'city' => 'nullable|string|max:255',
        'birth_date' => 'nullable|date', 'birth_place' => 'nullable|string|max:255', 'notes' => 'nullable|string',
    ];

    /** Mode d'emploi : routes, valeurs possibles et champs modifiables. */
    public function index(): JsonResponse
    {
        return response()->json([
            'application' => 'Nyleo',
            'routes' => [
                'GET /api/agent/dossiers?q=&statut=&en_cours=1&limite=50' => 'Liste des dossiers (recherche sur référence, titre, client, commune).',
                'GET /api/agent/dossiers/{id ou référence}' => 'Dossier complet : client, terrain, projet, CERFA, documents, devis, factures, journal.',
                'PATCH /api/agent/dossiers/{id ou référence}' => 'Met à jour des champs ; cerfa est fusionné avec l\'existant.',
                'POST /api/agent/dossiers/{id ou référence}/notes' => 'Ajoute une note au journal (message).',
                'POST /api/agent/dossiers/{id ou référence}/depot' => 'Enregistre le dépôt (date, numero, canal, portail, prevenir_client=false).',
                'POST /api/agent/dossiers/{id ou référence}/documents' => 'Ajoute un fichier (fichier, categorie, nom, visible_client=false).',
                'GET /api/agent/clients?q=' => 'Recherche de clients.',
                'GET|PATCH /api/agent/clients/{id}' => 'Fiche client, naissance comprise.',
                'GET /api/agent/documents/{id}/fichier' => 'Télécharge le fichier.',
            ],
            'statuts' => collect(DossierStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()]),
            'procedures' => collect(Procedure::cases())->mapWithKeys(fn ($p) => [$p->value => $p->label()]),
            'en_attente_de' => collect(WaitingOn::cases())->mapWithKeys(fn ($w) => [$w->value => $w->label()]),
            'priorites' => collect(Priority::cases())->pluck('value'),
            'categories_document' => DocumentCategory::options(),
            'champs_dossier_modifiables' => [...array_keys(self::DOSSIER_FIELDS), 'status', 'waiting_on', 'priority', 'cerfa'],
            'champs_client_modifiables' => array_keys(self::CLIENT_FIELDS),
            'cerfa' => 'Objet libre rangé sur le dossier : co_demandeur, emprise_avant, emprise_creee, surface_plancher_avant, surface_plancher_creee, stationnement_avant, stationnement_apres, parcelles, etc.',
        ]);
    }

    public function dossiers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $dossiers = Dossier::query()->with('client')
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q) {
                $like = '%'.$q.'%';
                $w->where('reference', 'like', $like)->orWhere('title', 'like', $like)
                    ->orWhere('site_city', 'like', $like)->orWhere('deposit_number', 'like', $like)
                    ->orWhereHas('client', fn ($c) => $c->where('last_name', 'like', $like)
                        ->orWhere('first_name', 'like', $like)->orWhere('company_name', 'like', $like)->orWhere('email', 'like', $like));
            }))
            ->when($request->query('statut'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->boolean('en_cours'), fn ($query) => $query->whereNotIn('status', Dossier::closedStatuses()))
            ->latest('id')->limit(min(max((int) $request->query('limite', 50), 1), 500))->get();

        return response()->json(['dossiers' => $dossiers->map(fn (Dossier $d) => [
            'id' => $d->id,
            'reference' => $d->reference,
            'titre' => $d->title,
            'procedure' => $d->procedure?->value,
            'nature' => $d->nature,
            'statut' => $d->status?->value,
            'statut_libelle' => $d->status?->label(),
            'client' => $d->client ? trim(($d->client->first_name ?? '').' '.$d->client->last_name) : null,
            'client_id' => $d->client_id,
            'commune' => $d->site_city,
            'code_postal' => $d->site_postal_code,
            'depot_le' => $d->deposit_date?->toDateString(),
            'depot_numero' => $d->deposit_number,
            'url' => route('agent.dossier', $d->id),
        ])]);
    }

    public function dossier(string $dossier): JsonResponse
    {
        return response()->json($this->dossierPayload($this->findDossier($dossier)));
    }

    public function updateDossier(Request $request, string $dossier): JsonResponse
    {
        $d = $this->findDossier($dossier);
        $data = $request->validate(self::partial(self::DOSSIER_FIELDS) + [
            'status' => ['sometimes', Rule::enum(DossierStatus::class)],
            'waiting_on' => ['sometimes', 'nullable', Rule::enum(WaitingOn::class)],
            'priority' => ['sometimes', Rule::enum(Priority::class)],
            'cerfa' => 'sometimes|array',
        ]);
        abort_if($data === [], 422, 'Aucun champ modifiable dans la requête.');

        if (array_key_exists('cerfa', $data)) {
            // Fusion : une clé envoyée à null est retirée, les autres clés existantes sont gardées.
            $d->cerfa_data = array_filter(array_merge($d->cerfa_data ?? [], $data['cerfa']), fn ($v) => $v !== null) ?: null;
            unset($data['cerfa']);
        }
        $d->fill($data);
        $changed = array_keys($d->getDirty());
        $d->save();

        if ($changed) {
            $d->log('assistant', 'Mis à jour par l\'assistant : '.implode(', ', $changed));
        }

        return response()->json($this->dossierPayload($d->fresh()));
    }

    public function addNote(Request $request, string $dossier): JsonResponse
    {
        $d = $this->findDossier($dossier);
        $data = $request->validate(['message' => 'required|string|max:5000']);
        $event = $d->log('assistant', $data['message']);

        return response()->json(['id' => $event->id, 'message' => $event->message], 201);
    }

    /** Dépôt en mairie. Le client n'est prévenu par e-mail que si prevenir_client vaut vrai. */
    public function deposit(Request $request, string $dossier): JsonResponse
    {
        $d = $this->findDossier($dossier);
        $data = $request->validate([
            'date' => 'required|date', 'numero' => 'nullable|string|max:255', 'canal' => 'nullable|string|max:255',
            'portail' => 'nullable|string|max:500', 'prevenir_client' => 'boolean',
        ]);
        $date = Carbon::parse($data['date']);
        if (! empty($data['portail'])) {
            $d->portal_url = $data['portail'];
        }

        if ($data['prevenir_client'] ?? false) {
            DossierWorkflow::markDeposited($d, $date, $data['numero'] ?? null, $data['canal'] ?? null);
        } else {
            $d->fill([
                'deposit_date' => $date, 'deposit_number' => $data['numero'] ?? null,
                'deposit_channel' => $data['canal'] ?? null, 'status' => DossierStatus::EnInstruction,
            ]);
            $d->decision_due_date = $d->computeDecisionDueDate();
            $d->save();
            $d->log('depose', "Dossier déposé en mairie le {$date->format('d/m/Y')}".(! empty($data['numero']) ? " (n° {$data['numero']})" : '').' — enregistré par l\'assistant, client non prévenu');
        }

        return response()->json($this->dossierPayload($d->fresh()));
    }

    public function addDocument(Request $request, string $dossier): JsonResponse
    {
        $d = $this->findDossier($dossier);
        $data = $request->validate([
            'fichier' => 'required|file|max:40960',
            'categorie' => ['nullable', Rule::enum(DocumentCategory::class)],
            'nom' => 'nullable|string|max:255',
            'visible_client' => 'boolean',
        ]);
        $file = $request->file('fichier');
        $doc = $d->documents()->create([
            'category' => $data['categorie'] ?? DocumentCategory::Autre->value,
            'name' => $data['nom'] ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'path' => $file->store("dossiers/{$d->id}", 'local'),
            'original_name' => $file->getClientOriginalName(),
            'uploaded_by' => 'admin',
            'visible_to_client' => (bool) ($data['visible_client'] ?? false),
        ]);
        $d->log('assistant', 'Document ajouté par l\'assistant : '.$doc->name);

        return response()->json($this->documentPayload($doc), 201);
    }

    public function clients(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $clients = Client::query()
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q) {
                $like = '%'.$q.'%';
                $w->where('last_name', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('company_name', 'like', $like)
                    ->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('city', 'like', $like);
            }))
            ->latest('id')->limit(min(max((int) $request->query('limite', 50), 1), 500))->get();

        return response()->json(['clients' => $clients->map(fn (Client $c) => $this->clientPayload($c))]);
    }

    public function client(Client $client): JsonResponse
    {
        return response()->json($this->clientPayload($client) + [
            'dossiers' => $client->dossiers()->latest('id')->get()->map(fn (Dossier $d) => [
                'id' => $d->id, 'reference' => $d->reference, 'titre' => $d->title, 'statut' => $d->status?->value,
            ]),
        ]);
    }

    public function updateClient(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate(self::partial(self::CLIENT_FIELDS));
        abort_if($data === [], 422, 'Aucun champ modifiable dans la requête.');
        $client->update($data);

        return response()->json($this->clientPayload($client->fresh()));
    }

    public function download(Document $document)
    {
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->original_name ?: basename($document->path));
    }

    /** {dossier} accepte l'identifiant ou la référence (N2026-155). */
    private function findDossier(string $key): Dossier
    {
        return Dossier::query()->when(ctype_digit($key), fn ($q) => $q->whereKey($key), fn ($q) => $q->where('reference', $key))->firstOrFail();
    }

    /** Toutes les règles deviennent facultatives : seuls les champs envoyés sont modifiés. */
    private static function partial(array $rules): array
    {
        return array_map(fn (string $rule) => 'sometimes|'.$rule, $rules);
    }

    private function clientPayload(Client $c): array
    {
        return $c->only(['id', 'type', 'civility', 'first_name', 'last_name', 'company_name', 'siret', 'email', 'phone',
            'address', 'postal_code', 'city', 'birth_place', 'notes', 'source', 'partner_id']) + [
                'birth_date' => $c->birth_date?->toDateString(),
                'naissance_connue' => (bool) ($c->birth_date && $c->birth_place),
            ];
    }

    private function documentPayload(Document $doc): array
    {
        return [
            'id' => $doc->id,
            'categorie' => $doc->category?->value,
            'nom' => $doc->displayName(),
            'fichier' => $doc->original_name ?: basename($doc->path),
            'type' => $doc->mime_type,
            'taille' => $doc->size,
            'version' => $doc->version,
            'depose_par' => $doc->uploaded_by,
            'visible_client' => $doc->visible_to_client,
            'valide_le' => $doc->validated_at?->toDateTimeString(),
            'modification_demandee_le' => $doc->change_requested_at?->toDateTimeString(),
            'remarque_client' => $doc->client_feedback,
            'ajoute_le' => $doc->created_at?->toDateTimeString(),
            'telechargement' => route('agent.document.download', $doc->id),
        ];
    }

    private function dossierPayload(Dossier $d): array
    {
        $d->load(['client', 'partner', 'documents', 'quotes.lines', 'invoices.lines', 'invoices.payments', 'events', 'pieceRequests']);
        $base = $d->attributesToArray();
        unset($base['cerfa_data']);

        return $base + [
            'statut_libelle' => $d->status?->label(),
            'procedure_libelle' => $d->procedure?->label(),
            'admin_url' => url("/admin/dossiers/{$d->id}"),
            'cerfa' => $d->cerfa_data ?? (object) [],
            'client' => $d->client ? $this->clientPayload($d->client) : null,
            'partenaire' => $d->partner?->attributesToArray(),
            'documents' => $d->documents->map(fn (Document $doc) => $this->documentPayload($doc))->values(),
            'devis' => $d->quotes->map(fn ($q) => $q->makeHidden(['client_snapshot', 'company_snapshot', 'signer_ip', 'signer_user_agent', 'signature_hash'])->toArray())->values(),
            'factures' => $d->invoices->map(fn ($i) => $i->makeHidden(['client_snapshot', 'company_snapshot'])->toArray())->values(),
            'demandes_de_pieces' => $d->pieceRequests->map->attributesToArray()->values(),
            'journal' => $d->events->take(200)->map(fn ($e) => [
                'date' => $e->created_at?->toDateTimeString(), 'type' => $e->type, 'message' => $e->message, 'visible_client' => (bool) $e->visible_to_client,
            ])->values(),
            'manque_pour_depot' => $this->missingForDeposit($d),
        ];
    }

    /** Ce qu'il reste à obtenir avant de pouvoir déposer en mairie. */
    private function missingForDeposit(Dossier $d): array
    {
        $cerfa = $d->cerfa_data ?? [];

        return array_values(array_filter([
            $d->client?->birth_date ? null : 'date de naissance du client',
            $d->client?->birth_place ? null : 'lieu de naissance du client',
            $d->site_address && $d->site_city ? null : 'adresse du terrain',
            $d->cadastre_section && $d->cadastre_number ? null : 'références cadastrales',
            $d->land_area ? null : 'surface du terrain',
            $d->nature || $d->description ? null : 'nature ou description des travaux',
            array_key_exists('emprise_creee', $cerfa) ? null : 'emprise au sol (cerfa.emprise_avant / emprise_creee)',
            array_key_exists('surface_plancher_creee', $cerfa) ? null : 'surface de plancher (cerfa.surface_plancher_avant / surface_plancher_creee)',
            $d->documents->contains(fn (Document $doc) => $doc->category === DocumentCategory::Plan) ? null : 'plans',
        ]));
    }
}
