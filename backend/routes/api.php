<?php

use App\Http\Controllers\AllocationController;
use App\Http\Controllers\AllocationPrintController;
use App\Http\Controllers\AllocationQuickAddController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\FuelUsageRecordController;
use App\Http\Controllers\MaintenanceLogController;
use App\Http\Controllers\MaintenanceReportShareController;
use App\Http\Controllers\NotificationSummaryController;
use App\Http\Controllers\PostTravelReportController;
use App\Http\Controllers\PreventiveMaintenanceChecklistController;
use App\Http\Controllers\PreventiveMaintenanceChecklistPrintController;
use App\Http\Controllers\RescheduleRequestController;
use App\Http\Controllers\RoleTransferController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\ShareReadController;
use App\Http\Controllers\SystemBackupController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\TripReportController;
use App\Http\Controllers\TripReportShareController;
use App\Http\Controllers\TripRequestShareController;
use App\Http\Controllers\TripSharingController;
use App\Http\Controllers\TripStatusUpdateController;
use App\Http\Controllers\TripViewController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\VehicleHistoryController;
use App\Http\Controllers\VehicleRequestController;
use Illuminate\Support\Facades\Route;

// ---------- Public ----------
// Login is the only route that can be used without a token.
// Login attempts are limited per username/IP pair and per IP.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/system-backups/restores/{restoreId}/status', [SystemBackupController::class, 'restoreStatus'])
    ->whereUuid('restoreId')
    ->middleware('signed:relative')
    ->name('system-backups.restore-status');

// ---------- Authenticated (every route below needs a valid token) ----------
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user']);
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('audit:LOGOUT,users');

    Route::middleware('role:super_admin,administrator,staff,faculty')->group(function () {
        Route::get('/allocations', [AllocationController::class, 'index']);
        Route::get('/allocations/{allocation}', [AllocationController::class, 'show'])
            ->whereNumber('allocation');
    });
    Route::middleware('role:super_admin,administrator,staff,faculty')->group(function () {
        Route::get('/vehicle-requests', [VehicleRequestController::class, 'index']);
        Route::get('/vehicle-requests/{vehicleRequest}', [VehicleRequestController::class, 'show'])
            ->whereNumber('vehicleRequest');
        Route::get('/reschedule-requests', [RescheduleRequestController::class, 'index']);
        Route::get('/trip-modification-requests', [RescheduleRequestController::class, 'index']);
    });

    // ---------- Fleet views for motorpool roles ----------
    // Staff may view the trip schedule and its related fleet details.
    Route::middleware('role:super_admin,administrator,staff')->group(function () {
        Route::get('/trips', [TripController::class, 'index']);
        Route::get('/trips/{trip}', [TripController::class, 'show'])->whereNumber('trip');
        Route::get('/drivers', [DriverController::class, 'index']);
        Route::get('/vehicles', [VehicleController::class, 'index']);
        Route::get('/vehicles/{vehicle}/status', [VehicleController::class, 'status']);
    });
    Route::middleware('role:super_admin,administrator')->group(function () {
        Route::get('/vehicles/{vehicle}/history', [VehicleHistoryController::class, 'index'])
            ->whereNumber('vehicle');
        Route::get('/trip-reports', [TripReportController::class, 'index']);
        Route::get('/trip-report-recipients', [TripReportShareController::class, 'recipients']);
        Route::get('/trip-report-shares', [TripReportShareController::class, 'index']);
        Route::post('/trip-report-shares', [TripReportShareController::class, 'store']);
        Route::delete('/trip-report-shares/{share}', [TripReportShareController::class, 'destroy'])
            ->whereNumber('share');
        Route::get('/maintenance-report-shares', [MaintenanceReportShareController::class, 'index']);
        Route::post('/maintenance-report-shares', [MaintenanceReportShareController::class, 'store']);
        Route::delete('/maintenance-report-shares/{share}', [MaintenanceReportShareController::class, 'destroy'])
            ->whereNumber('share');
        // Opening a shared trip request or report marks it read (Shared With Me badge).
        Route::post('/shares/{share}/read', [ShareReadController::class, 'store'])
            ->whereNumber('share');
    });

    // Trip-view state is per-user; drivers may only mark their own assigned trips viewed.
    Route::middleware('role:super_admin,administrator,staff,driver')->group(function () {
        Route::get('/trip-views', [TripViewController::class, 'index']);
        Route::post('/trips/{trip}/view', [TripViewController::class, 'store'])
            ->whereNumber('trip')
            ->middleware('audit:VIEW_TRIP_DETAILS,trips');

        // Driver status updates (departed, arrived, back on campus, ...). Drivers only for their own trips.
        Route::post('/trips/{trip}/status-updates', [TripStatusUpdateController::class, 'store'])
            ->whereNumber('trip')
            ->middleware('audit:UPDATE_TRIP_STATUS,trips');
    });

    // ---------- Allocation views and ticket sharing for motorpool roles ----------
    Route::middleware('role:super_admin,administrator,staff')->group(function () {
        Route::get('/allocation-options', [AllocationController::class, 'options']);
        Route::get('/allocations/{allocation}/print', [AllocationPrintController::class, 'show'])
            ->whereNumber('allocation');

        // Sending a trip request to an administrator
        Route::get('/admins', [TripRequestShareController::class, 'admins']);
        Route::get('/trip-request-shares', [TripRequestShareController::class, 'index']);
        Route::post('/trip-request-shares', [TripRequestShareController::class, 'store'])
            ->middleware('audit:SEND_TRIP_REQUEST,shares');
        Route::delete('/trip-request-shares/{share}', [TripRequestShareController::class, 'destroy'])
            ->whereNumber('share');
    });

    // ---------- Faculty and Driver trip views ----------
    Route::middleware('role:faculty,driver')->group(function () {
        Route::get('/my-trips', [TripController::class, 'myTrips'])
            ->middleware('audit:VIEW_MY_TRIPS,trips');
    });

    Route::middleware('role:faculty')->group(function () {
        Route::post('/vehicle-requests', [VehicleRequestController::class, 'store'])
            ->middleware('audit:CREATE_VEHICLE_REQUEST,vehicle_requests');
        Route::put('/vehicle-requests/{vehicleRequest}/edit', [VehicleRequestController::class, 'edit'])
            ->middleware('audit:EDIT_VEHICLE_REQUEST,vehicle_requests');
        Route::put('/trips/{trip}/edit', [TripController::class, 'edit'])
            ->whereNumber('trip')
            ->middleware('audit:EDIT_PENDING_TRIP,trips');
        Route::patch('/trips/{trip}/edit', [TripController::class, 'edit'])
            ->whereNumber('trip')
            ->middleware('audit:EDIT_PENDING_TRIP,trips');

        // Faculty request a trip modification; the administrator decides.
        Route::post('/allocations/{allocation}/reschedule-requests', [RescheduleRequestController::class, 'store'])
            ->whereNumber('allocation')
            ->middleware('audit:CREATE_RESCHEDULE_REQUEST,reschedule_requests');
        Route::post('/allocations/{allocation}/trip-modification-requests', [RescheduleRequestController::class, 'store'])
            ->whereNumber('allocation')
            ->middleware('audit:CREATE_TRIP_MODIFICATION_REQUEST,reschedule_requests');
    });

    // ---------- Motorpool roles ----------
    Route::middleware('role:super_admin,administrator,staff')->group(function () {
        // Sidebar numbers. One small call instead of four list calls on every page change.
        Route::get('/notifications/summary', [NotificationSummaryController::class, 'summary']);

    });

    // Vehicle request approval is reserved for Admin roles.
    Route::middleware('role:super_admin,administrator')->group(function () {
        Route::post('/vehicle-requests/on-site', [VehicleRequestController::class, 'storeOnSite'])
            ->middleware('audit:CREATE_ON_SITE_BOOKING,vehicle_requests');
        Route::patch('/vehicle-requests/{vehicleRequest}/status', [VehicleRequestController::class, 'updateStatus'])
            ->middleware('audit:UPDATE_VEHICLE_REQUEST_STATUS,vehicle_requests');
    });

    // Date change decisions: Admins and Staff.
    Route::middleware('role:super_admin,administrator,staff')->group(function () {
        Route::post('/reschedule-requests/{rescheduleRequest}/approve', [RescheduleRequestController::class, 'approve'])
            ->whereNumber('rescheduleRequest')
            ->middleware('audit:APPROVE_TRIP_MODIFICATION_REQUEST,reschedule_requests');
        Route::post('/reschedule-requests/{rescheduleRequest}/disapprove', [RescheduleRequestController::class, 'disapprove'])
            ->whereNumber('rescheduleRequest')
            ->middleware('audit:REJECT_TRIP_MODIFICATION_REQUEST,reschedule_requests');
        Route::post('/trip-modification-requests/{rescheduleRequest}/approve', [RescheduleRequestController::class, 'approve'])
            ->whereNumber('rescheduleRequest')
            ->middleware('audit:APPROVE_TRIP_MODIFICATION_REQUEST,reschedule_requests');
        Route::post('/trip-modification-requests/{rescheduleRequest}/reject', [RescheduleRequestController::class, 'disapprove'])
            ->whereNumber('rescheduleRequest')
            ->middleware('audit:REJECT_TRIP_MODIFICATION_REQUEST,reschedule_requests');
        Route::post('/allocations/{allocation}/reschedule', [RescheduleRequestController::class, 'reschedule'])
            ->whereNumber('allocation')
            ->middleware('audit:RESCHEDULE_ALLOCATION,allocations');
    });

    // ---------- Allocation actions for motorpool roles ----------
    // ---------- Shared rides ----------
    // Admins and staff decide whether a trip is shared (after asking the requester) and add riders.
    Route::middleware('role:super_admin,administrator,staff')->group(function () {
        Route::get('/routes', [RouteController::class, 'index']);
        Route::get('/vehicle-requests/{vehicleRequest}/shared-rides', [TripSharingController::class, 'options'])
            ->whereNumber('vehicleRequest');
        Route::patch('/trips/{trip}/sharing', [TripSharingController::class, 'update'])
            ->whereNumber('trip')
            ->middleware('audit:UPDATE_TRIP_SHARING,allocations');
        Route::post('/trips/{trip}/riders', [TripSharingController::class, 'storeRider'])
            ->whereNumber('trip')
            ->middleware('audit:ADD_TRIP_RIDER,allocations');
        Route::delete('/trips/{trip}/riders/{rider}', [TripSharingController::class, 'destroyRider'])
            ->whereNumber('trip')
            ->whereNumber('rider')
            ->middleware('audit:REMOVE_TRIP_RIDER,allocations');
    });

    // Predefined routes are managed by Admins.
    Route::middleware('role:super_admin,administrator')->group(function () {
        Route::post('/routes', [RouteController::class, 'store'])
            ->middleware('audit:CREATE_ROUTE,routes');
        Route::put('/routes/{route}', [RouteController::class, 'update'])
            ->whereNumber('route')
            ->middleware('audit:UPDATE_ROUTE,routes');
        Route::delete('/routes/{route}', [RouteController::class, 'destroy'])
            ->whereNumber('route')
            ->middleware('audit:DELETE_ROUTE,routes');
    });

    Route::middleware('role:super_admin,administrator,staff')->group(function () {
        Route::get('/vehicle-requests/approved', [VehicleRequestController::class, 'approved']);
        Route::post('/allocations', [AllocationController::class, 'store'])
            ->middleware('audit:CREATE_ALLOCATION,allocations');
        Route::put('/allocations/{allocation}', [AllocationController::class, 'update'])
            ->whereNumber('allocation')
            ->middleware('audit:UPDATE_ALLOCATION,allocations');
    });

    // Fleet master data can only be managed by the Super Admin.
    Route::middleware('role:super_admin')->group(function () {
        Route::post('/allocation-vehicles', [AllocationQuickAddController::class, 'storeVehicle'])
            ->middleware('audit:CREATE_VEHICLE,vehicles');
        Route::put('/allocation-vehicles/{vehicle}', [AllocationQuickAddController::class, 'updateVehicle'])
            ->whereNumber('vehicle')
            ->middleware('audit:UPDATE_VEHICLE,vehicles');
        Route::post('/allocation-vehicles/remove', [AllocationQuickAddController::class, 'destroyVehicles']);
    });

    // Maintenance monitoring and fleet forms are restricted to Admin roles.
    Route::middleware('role:super_admin,administrator')->group(function () {
        Route::get('/maintenance-logs', [MaintenanceLogController::class, 'index']);
        Route::post('/maintenance-logs', [MaintenanceLogController::class, 'store'])
            ->middleware('audit:CREATE_MAINTENANCE,vehicle_maintenance');
        Route::patch('/maintenance-logs/{maintenanceLog}', [MaintenanceLogController::class, 'update'])
            ->middleware('audit:UPDATE_MAINTENANCE,vehicle_maintenance');

        Route::get('/post-travel-reports', [PostTravelReportController::class, 'index']);
        Route::post('/post-travel-reports', [PostTravelReportController::class, 'store'])
            ->middleware('audit:CREATE_POST_TRAVEL_REPORT,post_travel_reports');
        Route::patch('/post-travel-reports/{postTravelReport}', [PostTravelReportController::class, 'update'])
            ->middleware('audit:UPDATE_POST_TRAVEL_REPORT,post_travel_reports');

        Route::get('/fuel-usage-records', [FuelUsageRecordController::class, 'index']);
        Route::post('/fuel-usage-records', [FuelUsageRecordController::class, 'store'])
            ->middleware('audit:CREATE_FUEL_USAGE_RECORD,fuel_usage_records');
        Route::patch('/fuel-usage-records/{fuelUsageRecord}', [FuelUsageRecordController::class, 'update'])
            ->middleware('audit:UPDATE_FUEL_USAGE_RECORD,fuel_usage_records');

        Route::get('/preventive-maintenance-checklists', [PreventiveMaintenanceChecklistController::class, 'index']);
        Route::post('/preventive-maintenance-checklists', [PreventiveMaintenanceChecklistController::class, 'store'])
            ->middleware('audit:CREATE_PREVENTIVE_MAINTENANCE_CHECKLIST,preventive_maintenance_checklists');
        Route::patch('/preventive-maintenance-checklists/{preventiveMaintenanceChecklist}', [PreventiveMaintenanceChecklistController::class, 'update'])
            ->middleware('audit:UPDATE_PREVENTIVE_MAINTENANCE_CHECKLIST,preventive_maintenance_checklists');
        // The printable checklist (legal size), built by the backend.
        Route::get('/preventive-maintenance-checklists/{preventiveMaintenanceChecklist}/print', [PreventiveMaintenanceChecklistPrintController::class, 'show'])
            ->whereNumber('preventiveMaintenanceChecklist');
    });

    // ---------- Super Admin only: accounts and audit history ----------
    Route::middleware('role:super_admin')->group(function () {
        Route::get('/system-backups', [SystemBackupController::class, 'index']);
        Route::post('/system-backups', [SystemBackupController::class, 'store']);
        Route::get('/system-backups/{filename}/download', [SystemBackupController::class, 'download'])
            ->where('filename', '[A-Za-z0-9_.-]+');
        Route::post('/system-backups/{filename}/restore', [SystemBackupController::class, 'restore'])
            ->where('filename', '[A-Za-z0-9_.-]+');

        Route::get('/users/role-transfer-options', [RoleTransferController::class, 'options']);
        Route::post('/users/role-transfers', [RoleTransferController::class, 'store']);
        Route::post('/register', [AuthController::class, 'register'])
            ->middleware('audit:CREATE_USER,users');
        Route::get('/users', [UserController::class, 'index'])
            ->middleware('audit:VIEW_USERS,users');
        Route::put('/users/{user}', [UserController::class, 'update'])
            ->whereNumber('user')
            ->middleware('audit:UPDATE_USER,users');
        Route::delete('/users/{user}', [UserController::class, 'requestDeletion'])
            ->whereNumber('user')
            ->middleware('audit:DEACTIVATE_USER,users');
        Route::post('/users/{user}/cancel-deletion', [UserController::class, 'cancelDeletion'])
            ->whereNumber('user')
            ->middleware('audit:RESTORE_USER,users');
        // Audit history is read-only and Super Admin-only.
        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('audit:VIEW_AUDIT_LOGS,audit_logs');
    });
});
