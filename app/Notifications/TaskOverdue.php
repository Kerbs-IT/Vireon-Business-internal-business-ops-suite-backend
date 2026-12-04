<?php

namespace App\Notifications;

use App\Models\Tasks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class TaskOverdue extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Tasks $task)
    {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    // public function toMail(object $notifiable): MailMessage
    // {
    //     return (new MailMessage)
    //         ->line('The introduction to the notification.')
    //         ->action('Notification Action', url('/'))
    //         ->line('Thank you for using our application!');
    // }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $dueDate = Carbon::parse($this->task->due_date);

        // the same class serves both the assignee and the manager
        $message = $notifiable->id === $this->task->assigned_to
            ? "Your task \"{$this->task->title}\" is overdue."
            : "A task in your project is overdue: \"{$this->task->title}\".";

        return [
            'task_id'    => $this->task->id,
            'project_id' => $this->task->project_id,
            'due_date'   => $dueDate->toDateString(),
            'message'    => $message,
        ];
    }
}
