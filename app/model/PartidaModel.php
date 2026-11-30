<?php

namespace app\model;

use Throwable;

class PartidaModel
{
    const VIDAS_MAXIMAS = 5;
    const MINUTOS_POR_VIDA = 10;
    const PREMIOS_RANKING_DIARIO = [1 => 100, 2 => 75, 3 => 50];
    const SEGUNDOS_POR_PREGUNTA = 15;
    const MARGEN_SEGUNDOS = 2;

    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function crear($usuarioId): int
    {
        $this->db->execute("INSERT INTO partida (usuario_id) VALUES (?)", [$usuarioId]);
        return (int)$this->db->lastInsertId();
    }

    public function recursosUsuario($usuarioId): array
    {
        $fila = $this->db->queryOne(
            "SELECT vidas, dinero,
                    GREATEST(TIMESTAMPDIFF(SECOND, vidas_actualizadas_en, NOW()), 0) AS segundos_desde_actualizacion
             FROM usuario WHERE id = ?",
            [$usuarioId]
        );
        if (!$fila) return ['vidas' => 0, 'dinero' => 0];

        $vidas = min(self::VIDAS_MAXIMAS, (int)$fila['vidas']);
        $intervaloSegundos = self::MINUTOS_POR_VIDA * 60;
        $recuperadas = (int)floor((int)$fila['segundos_desde_actualizacion'] / $intervaloSegundos);
        if ($recuperadas > 0 && $vidas < self::VIDAS_MAXIMAS) {
            $vidas = min(self::VIDAS_MAXIMAS, $vidas + $recuperadas);
            if ($vidas >= self::VIDAS_MAXIMAS) {
                $this->db->execute("UPDATE usuario SET vidas = ?, vidas_actualizadas_en = NOW() WHERE id = ?", [$vidas, $usuarioId]);
            } else {
                $segundosConsumidos = $recuperadas * $intervaloSegundos;
                $this->db->execute(
                    "UPDATE usuario SET vidas = ?, vidas_actualizadas_en = DATE_ADD(vidas_actualizadas_en, INTERVAL ? SECOND) WHERE id = ?",
                    [$vidas, $segundosConsumidos, $usuarioId]
                );
            }
        }
        $actualizado = $this->db->queryOne("SELECT vidas, dinero FROM usuario WHERE id = ?", [$usuarioId]);
        $proximaVida = null;
        if ((int)$actualizado['vidas'] < self::VIDAS_MAXIMAS) {
            $reloj = $this->db->queryOne(
                "SELECT GREATEST(0, ? - GREATEST(TIMESTAMPDIFF(SECOND, vidas_actualizadas_en, NOW()), 0)) AS segundos_restantes
                 FROM usuario WHERE id = ?",
                [$intervaloSegundos, $usuarioId]
            );
            $proximaVida = (int)($reloj['segundos_restantes'] ?? $intervaloSegundos);
        }
        return [
            'vidas' => min(self::VIDAS_MAXIMAS, (int)$actualizado['vidas']),
            'dinero' => (int)$actualizado['dinero'],
            'proxima_vida_segundos' => $proximaVida,
        ];
    }

    public function acreditarDinero($usuarioId, $monto): void
    {
        $this->db->execute(
            "UPDATE usuario SET dinero = dinero + ? WHERE id = ?",
            [max(0, (int)$monto), $usuarioId]
        );
    }

    public function canjearEstrategia($usuarioId, int $costo): bool
    {
        return $this->db->execute(
                "UPDATE usuario SET dinero = dinero - ? WHERE id = ? AND dinero >= ?",
                [$costo, $usuarioId, $costo]
            ) === 1;
    }

    public function registrarSalto($partidaId, $preguntaId): bool
    {
        return $this->db->execute(
                "UPDATE partida_pregunta SET opcion_elegida_id = NULL, correcta = 0
             WHERE partida_id = ? AND pregunta_id = ? AND correcta IS NULL",
                [$partidaId, $preguntaId]
            ) === 1;
    }

    public function premiarRankingDiario($usuarioId): array
    {
        $recursos = $this->recursosUsuario($usuarioId);
        $fila = $this->db->queryOne("SELECT premio_ranking_fecha FROM usuario WHERE id = ?", [$usuarioId]);
        $hoy = date('Y-m-d');
        if (($fila['premio_ranking_fecha'] ?? null) === $hoy) return $recursos;
        $posicion = $this->db->queryOne(
            "SELECT 1 + COUNT(*) AS posicion FROM usuario u2 JOIN usuario u ON u.id = ?
             WHERE u2.rol_id = 1 AND u2.cuenta_validada = 1
             AND u2.puntaje_diario_fecha = CURDATE()
             AND (u2.puntaje_diario > CASE WHEN u.puntaje_diario_fecha = CURDATE() THEN u.puntaje_diario ELSE 0 END
                  OR (u2.puntaje_diario = CASE WHEN u.puntaje_diario_fecha = CURDATE() THEN u.puntaje_diario ELSE 0 END AND u2.id < u.id))",
            [$usuarioId]
        );
        $premio = self::PREMIOS_RANKING_DIARIO[(int)($posicion['posicion'] ?? 0)] ?? 10;
        $this->db->execute("UPDATE usuario SET dinero = dinero + ?, premio_ranking_fecha = ? WHERE id = ?", [$premio, $hoy, $usuarioId]);
        $recursos['dinero'] += $premio;
        return $recursos;
    }

    public function estaEnCurso($partidaId, $usuarioId): bool
    {
        $fila = $this->db->queryOne(
            "SELECT id FROM partida WHERE id = ? AND usuario_id = ? AND estado = 'en_curso'",
            [$partidaId, $usuarioId]
        );
        return $fila !== null;
    }

    public function cantidadRespuestas($partidaId): int
    {
        $fila = $this->db->queryOne(
            "SELECT COUNT(*) AS total FROM partida_pregunta WHERE partida_id = ?",
            [$partidaId]
        );
        return $fila ? (int)$fila['total'] : 0;
    }

    // Devuelve la pregunta sin responder de la partida, o null si no hay ninguna.
    public function preguntaPendiente($partidaId)
    {
        return $this->db->queryOne(
            "SELECT id, pregunta_id, TIMESTAMPDIFF(SECOND, fecha, NOW()) AS segundos
             FROM partida_pregunta
             WHERE partida_id = ? AND correcta IS NULL LIMIT 1",
            [$partidaId]
        );
    }

    // Registra cuándo se mostro la pregunta para controlar el tiempo y evitar repetirla.
    public function marcarMostrada($partidaId, $preguntaId): void
    {
        $this->db->execute(
            "INSERT INTO partida_pregunta (partida_id, pregunta_id) VALUES (?, ?)",
            [$partidaId, $preguntaId]
        );
    }

    // Cierra las partidas abiertas del usuario (sin penalizar vidas).
    public function cerrarEnCurso($usuarioId): void
    {
        $this->db->beginTransaction();
        try {
            $this->cerrarPartidasAbiertas($usuarioId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Arranca una partida nueva en una sola transaccion. Se bloquea la fila del usuario para que dos "Jugar"
     * simultaneos no creen dos partidas en curso. Si la partida anterior tenia una pregunta sin responder
     * (se abandono), esa pregunta cuenta como incorrecta y cuesta una vida.
     * Devuelve el id de la partida, o null si el jugador se quedo sin vidas.
     */
    public function iniciarPartida($usuarioId): ?int
    {
        $this->db->beginTransaction();
        try {
            $this->db->queryOne("SELECT id FROM usuario WHERE id = ? FOR UPDATE", [$usuarioId]);
            if ($this->cerrarPartidasAbiertas($usuarioId)) {
                $this->perderVida($usuarioId);
            }
            if ($this->recursosUsuario($usuarioId)['vidas'] <= 0) {
                $this->db->commit();
                return null;
            }
            $partidaId = $this->crear($usuarioId);
            $this->db->commit();
            return $partidaId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // Descuenta una vida. El reloj de recuperacion solo arranca si el jugador tenia las vidas completas.
    private function perderVida($usuarioId): void
    {
        $this->db->execute(
            "UPDATE usuario SET vidas_actualizadas_en = NOW() WHERE id = ? AND vidas >= ?",
            [$usuarioId, self::VIDAS_MAXIMAS]
        );
        $this->db->execute(
            "UPDATE usuario SET vidas = GREATEST(vidas - 1, 0) WHERE id = ?",
            [$usuarioId]
        );
    }

    // Cierra las partidas abiertas del usuario (sin transaccion propia); true si habia una pregunta pendiente.
    private function cerrarPartidasAbiertas($usuarioId): bool
    {
        $perdidas = $this->db->execute(
            "UPDATE partida_pregunta pp
             JOIN partida pa ON pa.id = pp.partida_id
             SET pp.correcta = 0
             WHERE pa.usuario_id = ? AND pa.estado = 'en_curso' AND pp.correcta IS NULL",
            [$usuarioId]
        );
        $this->db->execute(
            "DELETE FROM partida
             WHERE usuario_id = ? AND estado = 'en_curso'
               AND NOT EXISTS (SELECT 1 FROM partida_pregunta pp WHERE pp.partida_id = partida.id)",
            [$usuarioId]
        );
        $this->db->execute(
            "UPDATE partida SET estado = 'finalizada', fecha_fin = NOW()
             WHERE usuario_id = ? AND estado = 'en_curso'",
            [$usuarioId]
        );

        return $perdidas > 0;
    }

    // Guarda la respuesta y actualiza el puntaje o las vidas; devuelve false si ya se habia respondido.
    public function registrarRespuesta($partidaId, $usuarioId, $preguntaId, $opcionId, $correcta, $protegerVida = false): bool
    {
        $this->db->beginTransaction();
        try {
            // Esta condicion evita registrar dos veces una respuesta si llegan pedidos simultaneos.
            $actualizadas = $this->db->execute(
                "UPDATE partida_pregunta SET opcion_elegida_id = ?, correcta = ?
                 WHERE partida_id = ? AND pregunta_id = ? AND correcta IS NULL",
                [$opcionId, $correcta ? 1 : 0, $partidaId, $preguntaId]
            );

            if ($actualizadas !== 1) {
                $this->db->rollBack();
                return false;
            }

            if ($correcta) {
                $this->db->execute(
                    "UPDATE partida SET puntaje = puntaje + 1 WHERE id = ? AND usuario_id = ?",
                    [$partidaId, $usuarioId]
                );
                $this->db->execute(
                    "UPDATE usuario
                     SET puntaje_total = puntaje_total + 1,
                         puntaje_diario = CASE WHEN puntaje_diario_fecha = CURDATE() THEN puntaje_diario + 1 ELSE 1 END,
                         puntaje_diario_fecha = CURDATE()
                     WHERE id = ?",
                    [$usuarioId]
                );
            } elseif (!$protegerVida) {
                // El reloj solo arranca al perder una vida con las vidas completas. Si ya estaba
                // corriendo (porque el jugador ya habia perdido otra), se deja como esta.
                $this->perderVida($usuarioId);
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function finalizar($partidaId, $usuarioId): void
    {
        $this->db->execute(
            "UPDATE partida SET estado = 'finalizada', fecha_fin = NOW()
             WHERE id = ? AND usuario_id = ? AND estado = 'en_curso'",
            [$partidaId, $usuarioId]
        );
    }

    // Devuelve las partidas recientes del jugador, desde la mas nueva.
    public function ultimasPartidas($usuarioId, $limite = 10): array
    {
        $filas = $this->db->queryAll(
            "SELECT id, puntaje, fecha_inicio
             FROM partida
             WHERE usuario_id = ?
               AND (estado = 'finalizada'
                    OR EXISTS (SELECT 1 FROM partida_pregunta pp WHERE pp.partida_id = partida.id))
             ORDER BY fecha_inicio DESC, id DESC
             LIMIT " . (int)$limite,
            [$usuarioId]
        );

        return array_map(function ($fila) {
            $puntos = (int)$fila['puntaje'];
            return [
                'id' => (int)$fila['id'],
                'fecha' => date('d/m/Y H:i', strtotime($fila['fecha_inicio'])),
                'puntos' => $puntos,
                'etiquetaPuntos' => $puntos === 1 ? 'punto' : 'puntos',
            ];
        }, $filas);
    }

    // Puntos ganados hoy por el jugador (en todas sus partidas); es el mismo criterio del filtro "Hoy" del ranking.
    public function getPuntajeHoy($usuarioId)
    {
        $resultado = $this->db->queryOne(
            "SELECT COUNT(*) AS puntos
             FROM partida_pregunta pp
             JOIN partida pa ON pa.id = pp.partida_id
             WHERE pa.usuario_id = ? AND pp.correcta = 1 AND pp.fecha >= CURDATE()",
            [$usuarioId]
        );
        return $resultado ? (int)$resultado['puntos'] : 0;
    }

    public function getPuntajePartida($partidaId)
    {
        $sql = "SELECT COUNT(*) as puntos FROM partida_pregunta WHERE partida_id = ? AND correcta = 1";
        $resultado = $this->db->queryOne($sql, [$partidaId]);
        return $resultado ? (int)$resultado['puntos'] : 0;
    }
}
