<?php

namespace App\Policies;

use App\Models\AdviceFeedback;
use App\Models\User;

/** Alleen lezen, voor wie aanvragen mag bekijken. Feedback wordt via de aanvraag gegeven en nooit gewijzigd of verwijderd. */
class AdviceFeedbackPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view_any_application');
    }

    public function view(User $user, AdviceFeedback $feedback): bool
    {
        return $user->can('view_application');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AdviceFeedback $feedback): bool
    {
        return false;
    }

    public function delete(User $user, AdviceFeedback $feedback): bool
    {
        return false;
    }
}
