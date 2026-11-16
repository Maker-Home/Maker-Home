<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * The faces the frontend serves (docs/design.md sections 5.4, 12 and 13), each with its own layout and
 * its own way home. A page shared by every face, such as the reauthentication's, is drawn in the face of the
 * form or page it serves, known by that request's path (POR-16), and in the public face where it serves
 * none.
 */
enum Face: string
{
    /** The admin screens, under `/admin`. */
    case Admin = 'admin';

    /** The member portal, under `/portal`. */
    case Portal = 'portal';

    /** The public pages, which belong to no signed-in face. */
    case Public = 'public';

    /**
     * The face a path on the frontend belongs to.
     *
     * @param  ?string  $path  The path; null when no request is served.
     */
    public static function of(?string $path): self
    {
        foreach ([self::Admin, self::Portal] as $face) {
            $prefix = '/'.$face->value;
            if ($path !== null && ($path === $prefix || str_starts_with($path, $prefix.'/') || str_starts_with($path, $prefix.'?'))) {
                return $face;
            }
        }

        return self::Public;
    }

    /**
     * The route name of the face's home, where its way home leads.
     */
    public function homeRoute(): string
    {
        return match ($this) {
            self::Admin => 'admin.home',
            self::Portal => 'portal.home',
            self::Public => 'public.home',
        };
    }

    /**
     * The words of the way home.
     */
    public function homeLabel(): string
    {
        return match ($this) {
            self::Admin => 'Back to the admin home',
            self::Portal => 'Back to your portal',
            self::Public => 'Back to the home page',
        };
    }
}
