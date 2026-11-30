<?php

/**
 * Reglas de acceso centralizadas. Todos los controladores las usan en lugar de repetir los chequeos.
 * Roles: 1 = jugador, 2 = editor, 3 = administrador.
 */
class Acceso
{
    const JUGADOR = 1;
    const EDITOR = 2;
    const ADMINISTRADOR = 3;

    public static function rol(): int
    {
        return (int)($_SESSION['rol_id'] ?? 0);
    }

    public static function estaLogueado(): bool
    {
        return isset($_SESSION['usuario_id']);
    }

    public static function esJugador(): bool
    {
        return self::rol() === self::JUGADOR;
    }

    public static function esStaff(): bool
    {
        return in_array(self::rol(), [self::EDITOR, self::ADMINISTRADOR], true);
    }

    // Pagina de inicio de cada rol.
    public static function inicioDelRol(?int $rol = null): string
    {
        switch ($rol ?? self::rol()) {
            case self::ADMINISTRADOR:
                return '/admin/panel';
            case self::EDITOR:
                return '/pregunta/inicio';
            default:
                return '/usuario/lobby';
        }
    }

    // Exige sesion iniciada; si no, manda al login. Devuelve el id del usuario.
    public static function exigirLogin(): int
    {
        if (!self::estaLogueado()) {
            Redirect::to('/usuario/login');
        }
        return (int)$_SESSION['usuario_id'];
    }

    // Exige uno de los roles indicados; si no, redirige al inicio del rol que si tiene. Devuelve el id del usuario.
    public static function exigirRol(int ...$roles): int
    {
        $usuarioId = self::exigirLogin();
        if (!in_array(self::rol(), $roles, true)) {
            $_SESSION['aviso_acceso'] = 'Tu rol no tiene permiso para entrar a esa sección.';
            Redirect::to(self::inicioDelRol());
        }
        return $usuarioId;
    }

    // Solo jugadores pueden jugar, sugerir y reportar preguntas.
    public static function exigirJugador(): int
    {
        $usuarioId = self::exigirLogin();
        if (!self::esJugador()) {
            $_SESSION['aviso_acceso'] = 'Tu rol no permite jugar.';
            Redirect::to(self::inicioDelRol());
        }
        return $usuarioId;
    }
}
