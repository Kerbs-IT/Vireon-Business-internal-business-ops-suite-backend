<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LeaveTypeController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\TaskController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Prompts\Task;
use SebastianBergmann\CodeCoverage\Report\Xml\Project;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::middleware('auth:sanctum')->group(function(){

    Route::post('/logout',[AuthController::class,'logout']);
    Route::get('/me',[AuthController::class,'me']);

    Route::put('/profile', [ProfileController::class, 'update']);
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])
        ->middleware('throttle:5,1');


    // All authenticated users
    Route::get('/departments', [DepartmentController::class, 'index']);
    Route::get('/leave-types', [LeaveTypeController::class, 'index']);
    Route::get('/leave-requests', [LeaveRequestController::class, 'index']);
    Route::get('/projects', [ProjectController::class, 'index']);

    // Admin only routes
    Route::middleware('role:admin') -> group(function(){
        
        // Route::post('/departments', [DepartmentController::class, 'store']);
        // Route::put('/departments/{id}', [DepartmentController::class, 'update']);
        // Route::delete('/departments/{id}', [DepartmentController::class, 'destroy']);

        // maangers list
        Route::get('/managers', [EmployeeController::class,'managers']);

        
    });

    Route::get('/leave-balances', [LeaveRequestController::class, 'balances']);

    Route::get('/leave-requests/booked', [LeaveRequestController::class, 'booked']);

    Route::apiResource('leave-types', LeaveTypeController::class)->except(['show']);

    // admin and manager routes
    Route::middleware('role:admin,manager')->group(function(){
        Route::get('/departments/options', [DepartmentController::class, 'options']);
        Route::apiResource('departments', DepartmentController::class);
        Route::patch('/departments/{id}/restore',[DepartmentController::class,'restore']);

        Route::post('/employees', [EmployeeController::class, 'store']);
        Route::put('/employees/{employee}', [EmployeeController::class, 'update']);
        Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);
        Route::patch('employees/{id}/restore', [EmployeeController::class, 'restore']);

    
        Route::post('/deactivate/{id}',[AuthController::class,'deactivate']);
        
        Route::patch('projects/{id}/restore', [ProjectController::class, 'restore']);

        
        // Route::post('/tasks', [TaskController::class, 'store']);
        // Route::delete('/tasks/{id}', [TaskController::class, 'destroy']);

        Route::put('/leave-requests/{leave_requests}/approve', [LeaveRequestController::class, 'approve']);
        Route::put('/leave-requests/{leave_requests}/reject', [LeaveRequestController::class, 'reject']);
        // roles
        Route::get('/roles',[RolesController::class,'index']);

        // team request
        Route::get('/team-leave-requests',[LeaveRequestController::class, 'teamLeaveRequest']);
        Route::get('/leave-calendar',[LeaveRequestController::class,'calendar']);

       
    });

    Route::middleware('role:admin,manager,employee')-> group(function(){
        Route::get('/my-leave-request',[LeaveRequestController::class,'index']);
        Route::apiResource('leaveRequests',LeaveRequestController::class);
        Route::put('leave-requests/{leaveRequest}', [LeaveRequestController::class, 'update']);

        Route::get('/leave-types', [LeaveTypeController::class,'index']);

        // activities log
        Route::get('activities', [ActivityController::class, 'index']);
        Route::get('dashboard', [DashboardController::class, 'index']);

        // list of view endpoint for the normal employees
        // project
        Route::get('/projects/lists', [ProjectController::class, 'list']);
        Route::apiResource('projects', ProjectController::class);
        Route::get('/projects/{project}/tasks', [TaskController::class, 'index']);
        Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus']);
        Route::apiResource('tasks', TaskController::class);
        Route::post('/tasks/{task}/comments', [CommentController::class, 'store']);
        Route::put('/comments/{comment}', [CommentController::class, 'update']);
        // employees endpoint
        Route::get('/employees', [EmployeeController::class, 'index']);
        Route::get('/employees/options', [EmployeeController::class, 'options']);
    });

    Route::prefix('report')->middleware(['auth:sanctum', 'can:view-reports'])->group(function () {
        // reports
        Route::get('/metric-card', [ReportsController::class, 'metricCard']);
        Route::get('/project-completion', [ReportsController::class, 'projectCompletion']);
        Route::get('/task-by-status', [ReportsController::class, 'tasksByStatus']);
        Route::get('/employee-tasks-overview', [ReportsController::class, 'employeesTaskOverview']);
        Route::get('/leave', [ReportsController::class, 'leaveThisWeek']);
        Route::get('/leave-by-month', [ReportsController::class, 'leaveByMonth']);
        Route::get('/need-attention', [ReportsController::class, 'needAttention']);
        Route::get('/summary-metrics', [ReportsController::class, 'summaryMetrics']);
    });



    // Employee-only-ish (any authenticated user files their own leave)
    Route::post('/leave-requests', [LeaveRequestController::class, 'store']);
    Route::middleware('auth')->get('/ai/weekly-summary', [AIController::class, 'weeklySummary']);
    Route::middleware(['auth', 'throttle:20,1'])->post('/ai/query', [AIController::class, 'query']);

    // notifcaitons
    Route::get('/notifications', fn(Request $r) => [
        'items'        => $r->user()->notifications()->latest()->limit(20)->get(),
        'unread_count' => $r->user()->unreadNotifications()->count(),
    ]);

    Route::patch('/notifications/{id}/read', function (Request $r, string $id) {
        $r->user()->notifications()->findOrFail($id)->markAsRead();
        return response()->noContent();
    });

    Route::patch('/notifications/read-all', function (Request $r) {
        $r->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->noContent();
    });
    
});

Route::post('/login',[AuthController::class,'login']);
