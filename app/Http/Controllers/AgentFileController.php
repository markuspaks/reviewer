<?php

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Models\AgentFile;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AgentFileController extends Controller
{
    public const KIND_LABELS = [
        AgentFile::KIND_CODE => 'Code: everyone',
        AgentFile::KIND_REVIEW => 'Review: reviewers only',
    ];

    public function index(Request $request): View
    {
        // Global files are everyone's; repository files only of the workspaces the user is a member of.
        $access = $request->user()->access();
        $files = AgentFile::orderBy('name')->get()->filter(fn(AgentFile $file) => $file->isGlobal() || $access->canSeeRepository($file->repository));
        $manageable = array_values(array_filter(AgentFile::KINDS, fn(string $kind) => $request->user()->can(Permission::manageRules($kind))));

        return view('files.index', [
            'manageableKinds' => array_intersect_key(self::KIND_LABELS, array_flip($manageable)),
            'globalFiles' => $files->whereNull('repository')->values(),
            'repositoryFiles' => $files->whereNotNull('repository')->sortBy('repository', SORT_NATURAL | SORT_FLAG_CASE)->groupBy('repository'),
            'repositories' => array_values(array_filter(AgentFile::knownRepositories(), $access->canSeeRepository(...))),
            'kinds' => self::KIND_LABELS,
            'maxLength' => AgentFile::MAX_LENGTH,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        Gate::authorize(Permission::manageRules($data['kind']));
        $this->authorizeRepository($request, $data['repository']);
        $file = AgentFile::create($data);

        return redirect()->to(url('files') . "#file-{$file->id}")->with('status', "Added {$file->name}.");
    }

    public function update(Request $request, AgentFile $file): RedirectResponse
    {
        $data = $this->validated($request, $file);
        Gate::authorize(Permission::manageRules($file->kind));
        Gate::authorize(Permission::manageRules($data['kind']));
        $this->authorizeRepository($request, $file->repository);
        $this->authorizeRepository($request, $data['repository']);
        $file->update($data);

        return redirect()->to(url('files') . "#file-{$file->id}")->with('status', "Saved {$file->name}.");
    }

    public function destroy(Request $request, AgentFile $file): RedirectResponse
    {
        Gate::authorize(Permission::manageRules($file->kind));
        $this->authorizeRepository($request, $file->repository);
        $file->delete();

        return redirect()->to(url('files'))->with('status', "Deleted {$file->name}.");
    }

    /**
     * A repository file is only for the members of its workspace; a global one (null) for everyone.
     */
    protected function authorizeRepository(Request $request, ?string $repository): void
    {
        abort_unless(
            $repository === null || $request->user()->access()->canSeeRepository($repository),
            403,
            $repository === null ? '' : $request->user()->access()->workspaceRefusal($repository),
        );
    }

    protected function validated(Request $request, ?AgentFile $file = null): array
    {
        $request->merge(['repository' => $request->input('repository') ?: null, 'name' => trim((string) $request->input('name'))]);

        return $request->validate(AgentFile::rules($request->input('repository'), $file), [
            'name.unique' => 'There is already a file with this name here.',
            'repository.regex' => 'Choose a repository from the list.',
            'kind.in' => 'Choose a kind from the list.',
        ]) + ['updated_by' => $request->user()->name];
    }
}
