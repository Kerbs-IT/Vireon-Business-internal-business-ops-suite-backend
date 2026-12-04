<?php

namespace App\Notifications;

use App\Models\Projects;
use Illuminate\Notifications\Notification;

class RemovedFromProject extends Notification
{
    public function __construct(public Projects $project) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        // no project_id: they can no longer open this project
        return [
            'message' => "You were removed from the project: {$this->project->name}", // adjust if your column is `title`
        ];
    }
}
