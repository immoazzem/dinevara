<?php

namespace App\Modules\Menu\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Category;

class CategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('menu.view');
    }

    public function view(User $user, Category $category): bool
    {
        return $user->can('menu.view');
    }

    public function create(User $user): bool
    {
        return $user->can('menu.edit');
    }

    public function update(User $user, Category $category): bool
    {
        return $user->can('menu.edit');
    }

    public function delete(User $user, Category $category): bool
    {
        return $user->can('menu.edit');
    }
}
