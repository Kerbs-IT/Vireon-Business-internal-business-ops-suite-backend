<?php

namespace App\Observers;

use App\Models\Comments;
use App\Notifications\TaskCommented;

class CommentObserver
{
    /**
     * Handle the Comments "created" event.
     */
    public function created(Comments $comment): void
    {
        $assignee = $comment->task?->assignee; // belongsTo(User::class, 'assigned_to')

        // don't notify people about their own comments
        if ($assignee && $assignee->id !== $comment->user_id) {
            $assignee->notify(new TaskCommented($comment));
        }
    }

    /**
     * Handle the Comments "updated" event.
     */
    public function updated(Comments $comments): void
    {
        //
    }

    /**
     * Handle the Comments "deleted" event.
     */
    public function deleted(Comments $comments): void
    {
        //
    }

    /**
     * Handle the Comments "restored" event.
     */
    public function restored(Comments $comments): void
    {
        //
    }

    /**
     * Handle the Comments "force deleted" event.
     */
    public function forceDeleted(Comments $comments): void
    {
        //
    }
}
