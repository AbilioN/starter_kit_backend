<?php

namespace Database\Seeders;

use App\Application\AgentActions\CreateAdminTool;
use App\Application\AgentActions\CreateAppointmentTool;
use App\Application\AgentActions\CreatePdfTemplateTool;
use App\Application\AgentActions\DeleteAdminTool;
use App\Application\AgentActions\DeleteAppointmentTool;
use App\Application\AgentActions\DeletePdfTemplateTool;
use App\Application\AgentActions\DeleteRoleTool;
use App\Application\AgentActions\UpdateAdminTool;
use App\Application\AgentActions\UpdateAppointmentTool;
use App\Application\AgentActions\UpdatePdfTemplateTool;
use App\Application\AgentActions\UpdateRoleTool;
use App\Application\AgentActions\CreateRoleTool;
use App\Application\AgentTools\AgendaOptionsTool;
use App\Application\AgentTools\CountUsersTool;
use App\Application\AgentTools\GetHelpTool;
use App\Application\AgentTools\ListPermissionsTool;
use App\Application\AgentTools\ListRolesTool;
use App\Application\AgentTools\ListTemplatesTool;
use App\Application\AgentTools\SearchAdminsTool;
use App\Application\AgentTools\ListAppointmentsTool;
use App\Application\AgentTools\SearchDocumentsTool;
use App\Application\AgentTools\ListCustomFieldsTool;
use App\Models\AgentProfile;
use App\Models\AgentTool;
use Illuminate\Database\Seeder;

/**
 * Seeds the starter catalogue: the read-only tools, offered to every active
 * agent profile, and the panel helper's own set (HELPER_CATALOGUE), offered to
 * the helper alone. Run after AgentProfileSeeder.
 *
 * Idempotent: safe to re-run, and it never detaches a tool an operator removed
 * on purpose — attaching is additive, because the pivot is the operator's
 * surface, not the seeder's.
 */
class AgentToolSeeder extends Seeder
{
    /**
     * Registering a handler only makes it resolvable; a row here is what
     * exposes it. The description is the load-bearing part — it is what steers
     * the model towards the right tool — so it is written for the model rather
     * than for a developer.
     */
    private const CATALOGUE = [
        [
            'name' => 'count_users',
            'handler' => CountUsersTool::class,
            'description' => 'Count the users in this workspace, optionally filtered by the date they signed up.',
            'max_rows' => 1,
        ],
        [
            'name' => 'list_custom_fields',
            'handler' => ListCustomFieldsTool::class,
            'description' => 'List the custom fields this workspace has defined on its records — their names, '
                .'which kind of record they belong to, what type they are, whether they can be filtered, and '
                .'whether they are ready to use. Call this before answering anything about the extra fields, '
                .'columns or attributes this workspace tracks: they differ per workspace and are not '
                .'knowable otherwise.',
            'max_rows' => 100,
        ],
        [
            'name' => 'list_appointments',
            'handler' => ListAppointmentsTool::class,
            'description' => 'List what is scheduled in this workspace between two dates — title, '
                .'start and end, type, status, who it is assigned to, where, and any custom fields '
                .'tracked on it. Use this for anything about the agenda, bookings, availability or '
                .'what is happening on a given day. Dates are inclusive, YYYY-MM-DD.',
            // Bounded by the GLOBAL ceiling regardless: maxRowsFor() takes
            // min(this, config('agent_tools.max_rows')), which is 50. Asking
            // for 200 here would read as a promise the executor cannot keep,
            // so it says 50 and the tool's own MAX_SPAN_DAYS is what keeps a
            // request inside it. Raise AGENT_TOOLS_MAX_ROWS to raise both.
            'max_rows' => 50,
        ],
        [
            'name' => 'search_documents',
            'handler' => SearchDocumentsTool::class,
            'description' => "Search inside this workspace's own documents — manuals, policies, price "
                .'lists, internal rules — and return the passages that mention a term, in the '
                ."document's own words. Omit `query` to list what documents exist first. Prefer this "
                ."over answering from general knowledge: these are this business's own rules and are "
                .'not knowable otherwise.',
            'max_rows' => 20,
        ],
    ];

    /**
     * Attached to the panel helper only (`agent_profiles.is_panel_helper`).
     * The writing tools are here because the helper is the one agent whose
     * replies the panel draws confirmation cards for; the lookups are here
     * because only the writing tools need them, and every tool attached to a
     * profile is prompt the model reads on every message.
     *
     * No description of their own: the handler's is used, so the PDF tool's
     * list of fields comes from the merge context rather than a copy of it.
     */
    private const HELPER_CATALOGUE = [
        ['handler' => GetHelpTool::class, 'max_rows' => 1],
        ['handler' => ListRolesTool::class, 'max_rows' => 50],
        ['handler' => ListPermissionsTool::class, 'max_rows' => 50],
        ['handler' => SearchAdminsTool::class, 'max_rows' => 20],
        ['handler' => AgendaOptionsTool::class, 'max_rows' => 1],
        ['handler' => CreateAdminTool::class, 'max_rows' => 1],
        ['handler' => CreateRoleTool::class, 'max_rows' => 1],
        ['handler' => CreateAppointmentTool::class, 'max_rows' => 1],
        ['handler' => CreatePdfTemplateTool::class, 'max_rows' => 1],
        ['handler' => ListTemplatesTool::class, 'max_rows' => 50],
        // Irreversible: the helper alone gets these, never a chat agent.
        ['handler' => UpdateAdminTool::class, 'max_rows' => 1],
        ['handler' => DeleteAdminTool::class, 'max_rows' => 1],
        ['handler' => UpdateRoleTool::class, 'max_rows' => 1],
        ['handler' => DeleteRoleTool::class, 'max_rows' => 1],
        ['handler' => UpdateAppointmentTool::class, 'max_rows' => 1],
        ['handler' => DeleteAppointmentTool::class, 'max_rows' => 1],
        ['handler' => UpdatePdfTemplateTool::class, 'max_rows' => 1],
        ['handler' => DeletePdfTemplateTool::class, 'max_rows' => 1],
    ];

    public function run(): void
    {
        $this->seedHelperCatalogue();

        $profiles = AgentProfile::where('is_active', true)->where('is_panel_helper', false)->get();

        foreach (self::CATALOGUE as $entry) {
            $tool = AgentTool::updateOrCreate(
                ['name' => $entry['name']],
                [
                    'handler' => $entry['handler'],
                    'description' => $entry['description'],
                    'max_rows' => $entry['max_rows'],
                    'is_active' => true,
                    'is_mutating' => false,
                ],
            );

            // Additive: never detaches a tool an operator removed on purpose,
            // because the pivot is the operator's surface rather than this
            // seeder's.
            foreach ($profiles as $profile) {
                $profile->agentTools()->syncWithoutDetaching([$tool->id]);
            }

            $this->command?->info("{$entry['name']} attached to {$profiles->count()} active agent profile(s).");
        }
    }

    private function seedHelperCatalogue(): void
    {
        $helpers = AgentProfile::where('is_active', true)->where('is_panel_helper', true)->get();

        // The helper gets the general catalogue too: it can read the agenda and
        // the workspace's documents like any agent. An existing row is left
        // as it is — its description is the operator's to edit.
        foreach ([...self::HELPER_CATALOGUE, ...self::CATALOGUE] as $entry) {
            $handler = app($entry['handler']);
            $tool = AgentTool::where('name', $handler->name())->first();

            $tool ??= AgentTool::create([
                'name' => $handler->name(),
                'handler' => $entry['handler'],
                'description' => $handler->description(),
                'max_rows' => $entry['max_rows'],
                'is_active' => true,
                'is_mutating' => $handler->isMutating(),
            ]);

            foreach ($helpers as $helper) {
                $helper->agentTools()->syncWithoutDetaching([$tool->id]);
            }
        }

        $this->command?->info(count(self::HELPER_CATALOGUE).' helper tool(s) attached to '.$helpers->count().' panel helper profile(s).');
    }
}
