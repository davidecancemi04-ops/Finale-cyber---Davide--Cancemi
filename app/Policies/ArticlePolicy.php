<?php

namespace App\Policies;

use App\Models\Article;
use App\Models\User;

// Bonus 5 - Policy sugli articoli (SEC11): accesso negato = 403.
class ArticlePolicy
{
    // Bonus 5 - il superadmin (admin + writer + revisor) puo' tutto.
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    // Bonus 5 - modifica: solo il writer proprietario (l'admin senza ruolo writer non scrive).
    public function update(User $user, Article $article): bool
    {
        return (bool) $user->is_writer && $user->id === $article->user_id;
    }

    // Bonus 5 - eliminazione: stesse regole della modifica.
    public function delete(User $user, Article $article): bool
    {
        return $this->update($user, $article);
    }

    // Bonus 5 - approvazione, rifiuto e ripristino: solo il revisor.
    public function review(User $user, Article $article): bool
    {
        return (bool) $user->is_revisor;
    }
}
