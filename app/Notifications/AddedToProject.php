<?php

namespace App\Notifications;

use App\Models\Projects;
use Illuminate\Notifications\Notification;

class AddedToProject extends Notification
{
    public function __construct(public Projects $project) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'project_id' => $this->project->id,
            'message' => "You were added to the project: {$this->project->name}", // adjust if your column is `title`
        ];
    }
}
