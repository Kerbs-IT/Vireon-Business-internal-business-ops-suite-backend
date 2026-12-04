<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProjectRequest;
use App\Models\Project_members;
use App\Models\Projects;
use App\Models\User;
use App\Notifications\AddedToProject;
use App\Notifications\RemovedFromProject;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

use function Illuminate\Support\now;

class ProjectController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $user   = Auth::user();
            $status = $request->query('status');
            $search = trim((string) $request->query('search', ''));

            // whitelist: anything else (including "all") means no status filter
            $allowedStatuses = ['active', 'completed', 'on_hold']; // adjust to your real values
            $status = in_array($status, $allowedStatuses, true) ? $status : null;

            $projects = Projects::with('members')
                // manager: only their own projects (unchanged)
                ->when($user->role_id == 2, fn($q) => $q->where('created_by', $user->id))
                ->when($status, fn($q) => $q->where('status', $status))
                // grouped, so the OR can't bypass the manager restriction above
                ->when($search !== '', function ($q) use ($search) {
                    $term = '%' . addcslashes($search, '%_\\') . '%';

                    $q->where(function ($q) use ($term) {
                        $q->where('name', 'like', $term)
                            ->orWhereHas('members', fn($m) => $m
                                ->where('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term)
                                ->orWhere('email', 'like', $term));
                    });
                })
                ->when($request->boolean('archived'), fn($q) => $q->onlyTrashed())
                ->latest()
                ->get();

            return response()->json($projects, 200);
        } catch (\Throwable $e) {
            Log::error('projects index failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to get the list of projects.'], 500);
        }
    }

    public function list(Request $request){
        try {
            $user   = Auth::user();
            $status = $request->query('status');
            $search = trim((string) $request->query('search', ''));

            // whitelist: anything else (including "all") means no status filter
            $allowedStatuses = ['active', 'completed', 'on_hold']; // adjust to your real values
            $status = in_array($status, $allowedStatuses, true) ? $status : null;

            $perPage = min((int) $request->input('per_page', 9), 100);
            $projects = Projects::with('members')
                -> withCount([
                    'tasks as total_tasks',
                    'tasks as completed_tasks' => fn ($q) => $q -> where('status','done')
                ])
                // manager: only their own projects (unchanged)
                ->when($user->role_id == 2, fn($q) => $q->where('created_by', $user->id))
                ->when($user->role_id == 3, fn($q) => $q->whereHas('members', fn($m) => $m->where('project_members.user_id', $user->id)))
                ->when($status, fn($q) => $q->where('status', $status))
                // grouped, so the OR can't bypass the manager restriction above
                ->when($search !== '', function ($q) use ($search) {
                    $term = '%' . addcslashes($search, '%_\\') . '%';

                    $q->where(function ($q) use ($term) {
                        $q->where('name', 'like', $term)
                            ->orWhereHas('members', fn($m) => $m
                                ->where('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term)
                                ->orWhere('email', 'like', $term));
                    });
                })
                ->when($request->boolean('archived'), fn($q) => $q->onlyTrashed())
                ->latest()
                ->orderByDesc('id')   // tiebreaker so pages stay stable
                ->paginate($perPage);

            return response()->json($projects, 200);
        } catch (\Throwable $e) {
            Log::error('projects index failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to get the list of projects.'], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ProjectRequest $request)
    {
        $user = $request->user();

        if ($user->role_id === 3) {
            return response()->json(['message' => 'You are not authorized to create a project.'], 403);
        }

        try {
            $project = DB::transaction(function () use ($request, $user) {
                $project = Projects::create([
                    ...$request->safe()->except('members'),
                    'start_date' => now(),
                    'created_by' => $user->id,
                ]);

                $memberIds = collect($request->validated('members'))
                    ->push($user->id)
                    ->unique()
                    ->values();

                $project->members()->attach($memberIds);

                return $project;
            });
        } catch (Throwable $e) {
            report($e); // logs the real error

            return response()->json(['message' => 'Unable to create the project.'], 500);
        }

        // notify everyone except the creator
        $recipients = $project->members()->whereKeyNot($user->id)->get();

        rescue(fn() => Notification::send($recipients, new AddedToProject($project)));

        return response()->json([
            'message' => 'Project created successfully.',
            'data'    => $project->load('members:id,first_name,last_name,position'),
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, $id)
    {
        $project = Projects::with('members')
            ->withCount([
                'tasks as total_tasks',
                'tasks as completed_tasks' => fn($q) => $q->where('status', 'done'),
            ])
            ->findOrFail($id); // 404 if it doesn't exist

        if (! $project->isAccessibleBy($request->user())) {
            return response()->json(['message' => 'You are not part of this project.'], 403);
        }

        return response()->json($project, 200);
    }

    /**
     * Update the specified resource in storage.
     */

   
    public function update(ProjectRequest $request, Projects $project)
    {
        try {
            $user = $request->user();

            // managers can only edit projects they created (same rule as index)
            if ($user->role_id == 2 && $project->created_by != $user->id) {
                return response()->json([
                    'message' => 'You can only edit projects you created.',
                ], 403);
            }

            $changes = DB::transaction(function () use ($request, $project) {
                $project->update($request->safe()->except('members'));

                // leave members alone if the request didn't include them
                if (! $request->has('members')) {
                    return ['attached' => [], 'detached' => []];
                }

                // 1. who is in the project now (before changing anything)
                $oldIds = $project->members()->pluck('users.id')->map(fn($id) => (int) $id);

                // 2. who should be in it after the update
                $newIds = collect($request->validated('members'))
                    ->push($project->created_by)
                    ->map(fn($id) => (int) $id)
                    ->unique()
                    ->values();

                // 3. replace the members, as you did before
                $project->members()->detach();
                $project->members()->attach($newIds->all());

                // 4. the difference is what we notify about
                return [
                    'attached' => $newIds->diff($oldIds)->values()->all(),
                    'detached' => $oldIds->diff($newIds)->values()->all(),
                ];
            });

            
        } catch (\Throwable $e) {
            Log::error('Update project failed: ' . $e->getMessage());

            return response()->json(['message' => 'Unable to update the project.'], 500);
        }

        // don't notify the person making the edit
        $added = User::whereKey($changes['attached'])->whereKeyNot($user->id)->get();
        $removed = User::whereKey($changes['detached'])->whereKeyNot($user->id)->get();
        rescue(fn() => Notification::send($added, new AddedToProject($project)));
        rescue(fn() => Notification::send($removed, new RemovedFromProject($project)));

        return response()->json([
            'message' => 'Project updated successfully.',
            'data'    => $project->fresh()->load('members:id,first_name,last_name,position'),
        ], 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Projects $project)
    {
        try {
            $user = $request->user();

            if ($user->role_id == 3) {
                return response()->json(['message' => 'Not authorized.'], 403);
            }
            if ($user->role_id == 2 && $project->created_by != $user->id) {
                return response()->json(['message' => 'You can only delete your own projects.'], 403);
            }

            DB::transaction(function () use ($project) {
                $project->tasks()->delete(); // soft deletes each task
                $project->delete();
            });

            return response()->json(['message' => 'Project deleted.']);
        } catch (\Throwable $e) {
            Log::error('Delete project failed: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to delete the project.'], 500);
        }
    }

    public function manageMembers(Request $request)
    {
        return response()->json(['message' => 'Projects created (stub)']);
    }

    public function restore(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless(in_array($user->role_id, [1, 2]), 403);

        $project = Projects::onlyTrashed()->findOrFail($id);

        // a manager can only restore their own projects
        abort_if($user->role_id == 2 && $project->created_by !== $user->id, 403);

        $project->restore();

        return response()->json(['message' => 'Project restored.']);
    }

   
}
