<?php

namespace App\Support\Hr;

use Illuminate\Support\Facades\Route;

/**
 * EA-6 (A-05, WCAG 2.4.2): every page gets a title that says where you are ("Leave · Dot.HR", "Payroll inputs: new · Dot.HR")
 * instead of the same "Dot.HR" everywhere, so screen-reader users, tab strips and history can tell pages apart. A page can
 * pass its own (`<x-slot name="title">`); otherwise the route decides.
 */
final class PageTitle
{
    private const SECTIONS = [
        'dashboard' => 'Home', 'me' => 'Your career profile', 'my-work' => 'My work', 'notifications' => 'Notifications',
        'employees' => 'Employees', 'positions' => 'Positions', 'leave-requests' => 'Leave', 'leave-types' => 'Leave types',
        'hiring' => 'Hiring', 'jobs' => 'Jobs', 'people' => 'Career profile', 'cases' => 'Employee relations',
        'plans' => 'Improvement plans', 'payroll' => 'Payroll inputs', 'insights' => 'Insights', 'schedule' => 'Schedule',
        'attendance' => 'Attendance', 'timesheets' => 'Timesheets', 'training' => 'Training', 'learning' => 'Learning paths',
        'reviews' => 'Reviews', 'feedback' => 'Feedback', 'competencies' => 'Competencies', 'certifications' => 'Certifications',
        'lifecycle' => 'Onboarding and offboarding', 'leaving' => 'Leaving', 'contractors' => 'Contractors',
        'policies' => 'Policies', 'documents' => 'Documents', 'requests' => 'HR requests', 'access' => 'Access',
        'audit-log' => 'Audit log', 'teams' => 'Team settings', 'profile' => 'Your profile', 'policy' => 'Privacy policy',
        'terms' => 'Terms of service', 'cookies' => 'Cookie policy',
    ];

    public static function make(?string $own = null): string
    {
        $own = trim(strip_tags((string) $own));

        $title = $own !== '' ? $own : self::fromRoute();

        return $title !== null && $title !== '' ? $title.' · Dot.HR' : 'Dot.HR';
    }

    private static function fromRoute(): ?string
    {
        $name = (string) Route::currentRouteName();
        if ($name === '') {
            return null;
        }

        $exact = [
            'employees.show' => 'Employee record', 'leave-requests.show' => 'Leave request', 'hiring.candidates' => 'Candidates',
            'hiring.show' => 'Role pipeline', 'hiring.applications.show' => 'Application', 'schedule.swaps' => 'Shift swaps',
            'cases.show' => 'Case', 'plans.show' => 'Improvement plan', 'reviews.show' => 'Review', 'contractors.show' => 'Engagement',
            'requests.show' => 'HR request', 'lifecycle.show' => 'Checklist', 'jobs.show' => 'Job',
        ];
        if (isset($exact[$name])) {
            return $exact[$name];
        }

        $parts = explode('.', $name);
        $section = self::SECTIONS[$parts[0]] ?? null;
        if ($section === null) {
            return null;
        }

        $last = end($parts);

        return match ($last) {
            'create', 'new' => $section.': new',
            'edit' => $section.': edit',
            default => $section,
        };
    }
}
