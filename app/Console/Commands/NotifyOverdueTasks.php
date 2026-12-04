<?php

namespace App\Console\Commands;

use App\Models\Tasks;
use App\Models\User;
use App\Notifications\TaskOverdue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:notify-overdue-tasks')]
#[Description('Command description')]
class NotifyOverdueTasks extends Command
{
    
    protected $signature = 'tasks:notify-overdue';

    public function handle(): void
    {
        Tasks::with(['assignee', 'project.manager'])
            ->whereDate('due_date', '<', today())
            ->where('status', '!=', 'done')
            ->chunkById(100, function ($tasks) {
                foreach ($tasks as $task) {
                    collect([$task->assignee, $task->project?->manager])
                        ->filter()
                        ->unique('id') // manager may also be the assignee
                        ->each(function (User $user) use ($task) {
                            $alreadySent = $user->notifications()
                                ->where('type', TaskOverdue::class)
                                ->where('data->task_id', $task->id)
                                ->exists();

                            if (! $alreadySent) {
                                $user->notify(new TaskOverdue($task));
                            }
                        });
                }
            });
    }
}
