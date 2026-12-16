<?php

namespace App\Modules\Menu\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Product;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('menu.view');
    }

    public function view(User $user, Product $product): bool
    {
        return $user->can('menu.view');
    }

    public function create(User $user): bool
    {
        return $user->can('menu.edit');
    }

    public function update(User $user, Product $product): bool
    {
        return $user->can('menu.edit') || $user->can('menu.86');
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->can('menu.edit');
    }
}
