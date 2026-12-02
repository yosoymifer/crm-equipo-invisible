<?php
require __DIR__ . '/lib.php';
$u = requiere_login();
$cfg = agenda_config();

// A dónde volver después de una acción (solo páginas del propio CRM).
function destino_seguro(string $v, string $def = 'citas.php'): string
{
    return preg_match('/^(citas|conversacion)\.php(\?[A-Za-z0-9=&_\-]*)?$/', $v) ? $v : $def;
}

// Lee la fecha y hora de la cita: del selector de horarios libres o de los campos fecha + hora.
function leer_inicio(): ?string
{
    $hueco = (string)($_POST['hueco'] ?? '');
    if ($hueco !== '' && $hueco !== 'otro') {
        [$f, $h] = array_pad(explode(' ', $hueco, 2), 2, '');
    } else {
        $f = (string)($_POST['fecha'] ?? '');
        $h = substr((string)($_POST['hora'] ?? ''), 0, 5);
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h)) return null;
    return "$f $h:00";
}

// Avisa (sin bloquear) si la cita se cruza con otra.
function aviso_choque(int $id, string $inicio, int $dur): void
{
    $ts = strtotime($inicio);
    $ch = choque_cita($ts, $dur, citas_ocupadas(date('Y-m-d 00:00:00', $ts), date('Y-m-d H:i:s', $ts + $dur * 60), [$id]));
    if ($ch && ($o = cita((int)$ch['id']))) {
        flash('alerta', 'Ojo: esta cita se cruza con la de ' . (trim((string)$o['nombre']) ?: 'otro contacto') . ' (' . cuando_cita($o['inicio']) . ').');
    }
}

function enlace_recordatorio(array $ci): string
{
    if (empty($ci['telefono'])) return '';
    $ts = strtotime($ci['inicio']);
    $nombre = trim((string)$ci['nombre']);
    $texto = 'Hola' . (nombre_desconocido($nombre) ? '' : ' ' . $nombre) . ' 👋 Te escribimos para recordarte tu cita del '
        . fecha_larga($ts) . ' a las ' . hora_bonita($ts) . '. ¿Nos confirmas tu asistencia? 🙌';
    return 'https://wa.me/' . wa_numero((string)$ci['telefono']) . '?text=' . rawurlencode($texto);
}

// ---------- Acciones
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string)($_POST['accion'] ?? '');
    $volver = destino_seguro((string)($_POST['volver_a'] ?? ''));

    if ($accion === 'crear') {
        $cid = (int)($_POST['contacto_id'] ?? 0);
        $inicio = leer_inicio();
        $dur = max(5, min(600, (int)($_POST['duracion'] ?? $cfg['duracion'])));
        $estado = in_array($_POST['estado'] ?? '', ESTADOS_CITA, true) ? $_POST['estado'] : 'Confirmada';
        $notas = trim((string)($_POST['notas'] ?? ''));
        if ($cid === 0 && $inicio) {
            $nombre = trim((string)($_POST['nuevo_nombre'] ?? ''));
            $tel = normalizar_telefono((string)($_POST['nuevo_telefono'] ?? ''));
            $existe = $tel ? q('SELECT id FROM contactos WHERE telefono = ?', [$tel])->fetchColumn() : false;
            if ($existe) $cid = (int)$existe;
            elseif ($nombre !== '' || $tel) $cid = crear_contacto(['nombre' => mb_substr($nombre, 0, 100) ?: null, 'telefono' => $tel, 'origen' => 'Manual', 'etapa' => 'Interesado']);
        }
        if (!$inicio) {
            flash('error', 'Elige un horario o escribe una fecha y hora válidas.');
        } elseif (!$cid || !contacto($cid)) {
            flash('error', 'Elige un contacto o escribe el nombre de uno nuevo.');
        } else {
            $id = crear_cita($cid, $inicio, $dur, (string)($_POST['motivo'] ?? ''), $estado, 'Manual', $notas ?: null);
            flash('ok', 'Cita agendada: ' . cuando_cita($inicio) . '.');
            aviso_choque($id, $inicio, $dur);
            if ($volver === 'citas.php') $volver = 'citas.php?semana=' . substr($inicio, 0, 10) . '&id=' . $id;
        }
        ir($volver);
    }

    $id = (int)($_POST['id'] ?? 0);
    $ci = $id ? cita($id) : null;

    if ($accion === 'estado' && $ci) {
        $estado = (string)($_POST['estado'] ?? '');
        cambiar_estado_cita($id, $estado);
        flash('ok', 'Cita marcada como «' . $estado . '».');
        ir($volver);
    }

    if ($accion === 'editar' && $ci) {
        $inicio = leer_inicio();
        $dur = max(5, min(600, (int)($_POST['duracion'] ?? $ci['duracion'])));
        if (!$inicio) {
            flash('error', 'Escribe una fecha y hora válidas.');
        } else {
            $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')) ?: 'Cita', 0, 150);
            $notas = trim((string)($_POST['notas'] ?? ''));
            q('UPDATE citas SET inicio = ?, duracion = ?, motivo = ?, notas = ?, actualizado = ? WHERE id = ?',
                [$inicio, $dur, $motivo, $notas ?: null, ahora(), $id]);
            // Si la próxima acción del contacto era esta cita, la movemos también.
            $c = contacto((int)$ci['contacto_id']);
            if ($c && str_starts_with((string)$c['proxima_accion'], 'Cita: ') && $c['proxima_fecha'] === substr($ci['inicio'], 0, 10)) {
                q('UPDATE contactos SET proxima_accion = ?, proxima_fecha = ?, actualizado = ? WHERE id = ?',
                    ['Cita: ' . $motivo . ' (' . hora_bonita(strtotime($inicio)) . ')', substr($inicio, 0, 10), ahora(), (int)$c['id']]);
            }
            flash('ok', 'Cita actualizada: ' . cuando_cita($inicio) . '.');
            if (in_array($ci['estado'], ESTADOS_CITA_ACTIVOS, true)) aviso_choque($id, $inicio, $dur);
            if (str_starts_with($volver, 'citas.php')) $volver = 'citas.php?semana=' . substr($inicio, 0, 10) . '&id=' . $id;
        }
        ir($volver);
    }

    if ($accion === 'eliminar' && $ci) {
        q('DELETE FROM citas WHERE id = ?', [$id]);
        flash('ok', 'Cita eliminada.');
        ir(preg_replace('/&id=\d+/', '', $volver));
    }

    if ($accion === 'horario') {
        $dias = array_values(array_intersect(array_map('intval', (array)($_POST['dias'] ?? [])), [1, 2, 3, 4, 5, 6, 7]));
        $hora = fn($k) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', substr((string)($_POST[$k] ?? ''), 0, 5)) ? substr((string)$_POST[$k], 0, 5) : '';
        $desde = $hora('desde');
        $hasta = $hora('hasta');
        $dd = $hora('descanso_desde');
        $dh = $hora('descanso_hasta');
        if (!$dias) {
            flash('error', 'Elige al menos un día de atención.');
        } elseif ($desde === '' || $hasta === '' || minutos($hasta) <= minutos($desde)) {
            flash('error', 'Revisa el horario: la hora de cierre debe ser después de la de apertura.');
        } elseif (($dd === '') !== ($dh === '') || ($dd !== '' && minutos($dh) <= minutos($dd))) {
            flash('error', 'Revisa el descanso: pon la hora de inicio y la de fin (o deja ambas vacías).');
        } else {
            guardar_ajuste('agenda_dias', implode(',', $dias));
            guardar_ajuste('agenda_desde', $desde);
            guardar_ajuste('agenda_hasta', $hasta);
            guardar_ajuste('agenda_descanso_desde', $dd);
            guardar_ajuste('agenda_descanso_hasta', $dh);
            guardar_ajuste('agenda_duracion', (string)max(10, min(480, (int)($_POST['duracion'] ?? 60))));
            guardar_ajuste('agenda_adelante', (string)max(1, min(60, (int)($_POST['adelante'] ?? 14))));
            guardar_ajuste('agenda_anticipacion', (string)max(0, min(72, (int)($_POST['anticipacion'] ?? 2))));
            guardar_ajuste('agenda_ia', isset($_POST['agenda_ia']) ? '1' : '0');
            guardar_ajuste('agenda_ia_estado', ($_POST['ia_estado'] ?? '') === 'Pendiente' ? 'Pendiente' : 'Confirmada');
            flash('ok', isset($_POST['agenda_ia'])
                ? '¡Guardado! Tu agente ya agenda citas solo dentro de este horario.'
                : 'Horario guardado. Tu agente todavía no agenda solo: activa el interruptor cuando quieras.');
        }
        ir('citas.php');
    }
    ir($volver);
}

// ---------- Datos para la página
$vista = ($_GET['vista'] ?? '') === 'lista' ? 'lista' : 'semana';
$filtro = in_array($_GET['filtro'] ?? '', ['proximas', 'pasadas', 'canceladas'], true) ? $_GET['filtro'] : 'proximas';
$ref = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['semana'] ?? '')) ? strtotime($_GET['semana']) : false;
$ref = $ref ?: time();
$lunes = strtotime('-' . ((int)date('N', $ref) - 1) . ' days', strtotime(date('Y-m-d', $ref)));
$qs = $vista === 'lista' ? 'vista=lista&filtro=' . $filtro : 'semana=' . date('Y-m-d', $lunes);
$aqui = 'citas.php?' . $qs;

$detalle = isset($_GET['id']) ? cita((int)$_GET['id']) : null;
$huecos = agenda_huecos();
$libres_7 = array_sum(array_map('count', array_filter($huecos, fn($f) => $f < date('Y-m-d', strtotime('+7 day')), ARRAY_FILTER_USE_KEY)));
$contactos = q('SELECT id, nombre, telefono FROM contactos ORDER BY COALESCE(ultimo_mensaje, actualizado) DESC LIMIT 500')->fetchAll();
$pre_contacto = (int)($_GET['contacto'] ?? 0);

$hoy_ini = date('Y-m-d 00:00:00');
$manana_ini = date('Y-m-d 00:00:00', strtotime('tomorrow'));
$n_hoy = (int)q("SELECT COUNT(*) FROM citas WHERE estado IN ('Pendiente', 'Confirmada') AND inicio >= ? AND inicio < ?", [$hoy_ini, $manana_ini])->fetchColumn();
$n_pendientes = (int)q("SELECT COUNT(*) FROM citas WHERE estado = 'Pendiente' AND inicio >= ?", [$hoy_ini])->fetchColumn();

$sql_base = 'SELECT ci.*, co.nombre, co.telefono FROM citas ci JOIN contactos co ON co.id = ci.contacto_id ';
if ($vista === 'semana') {
    $citas = q($sql_base . 'WHERE ci.inicio >= ? AND ci.inicio < ? ORDER BY ci.inicio',
        [date('Y-m-d 00:00:00', $lunes), date('Y-m-d 00:00:00', strtotime('+7 day', $lunes))])->fetchAll();
} elseif ($filtro === 'proximas') {
    $citas = q($sql_base . "WHERE ci.estado IN ('Pendiente', 'Confirmada') AND ci.inicio >= ? ORDER BY ci.inicio LIMIT 300", [$hoy_ini])->fetchAll();
} elseif ($filtro === 'pasadas') {
    $citas = q($sql_base . "WHERE ci.estado <> 'Cancelada' AND ci.inicio < ? ORDER BY ci.inicio DESC LIMIT 200", [ahora()])->fetchAll();
} else {
    $citas = q($sql_base . "WHERE ci.estado = 'Cancelada' ORDER BY ci.inicio DESC LIMIT 200")->fetchAll();
}

function nombre_cita(array $ci): string
{
    return trim((string)$ci['nombre']) ?: ($ci['telefono'] ?: 'Sin nombre');
}

function chip_cita(array $ci, string $qs): string
{
    $ts = strtotime($ci['inicio']);
    return '<a class="cita cita-' . clase_estado($ci['estado']) . '" href="citas.php?' . h($qs) . '&id=' . (int)$ci['id'] . '">'
        . '<span class="cita-hora">' . h(hora_bonita($ts)) . ($ci['origen'] === 'IA' ? ' <span title="La agendó tu agente">🤖</span>' : '') . '</span>'
        . '<b>' . h(nombre_cita($ci)) . '</b><span class="suave">' . h($ci['motivo']) . '</span></a>';
}

function boton_estado(int $id, string $estado, string $texto, string $volver, string $clase = 'btn btn-sec btn-chico'): string
{
    return '<form method="post">' . csrf_campo() . '<input type="hidden" name="accion" value="estado">'
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="estado" value="' . h($estado) . '">'
        . '<input type="hidden" name="volver_a" value="' . h($volver) . '">'
        . '<button class="' . $clase . '" type="submit">' . h($texto) . '</button></form>';
}

cabecera('Citas', 'citas');
?>
<div class="titulo-pagina">
    <h1>Citas</h1>
    <div class="acciones">
        <button class="btn" type="button" data-abrir="nueva">+ Agendar cita</button>
        <button class="btn btn-sec" type="button" data-abrir="horario">⚙️ Horario y agente</button>
    </div>
</div>

<?php if (!$cfg['ia']): ?>
<div class="aviso aviso-alerta"><b>Tu agente todavía no agenda citas solo.</b> Revisa tu horario de atención y activa
    «Mi agente agenda citas» para que reserve por WhatsApp y la web sin que tengas que intervenir.
    <button class="btn-texto" type="button" data-abrir="horario">Configurar ahora →</button></div>
<?php endif; ?>

<div class="resumen-citas">
    <div class="tarjeta resumen"><span class="resumen-num"><?= $n_hoy ?></span><span class="suave">cita<?= $n_hoy === 1 ? '' : 's' ?> hoy</span></div>
    <div class="tarjeta resumen"><span class="resumen-num"><?= $libres_7 ?></span><span class="suave">horarios libres en 7 días</span></div>
    <div class="tarjeta resumen<?= $n_pendientes ? ' resumen-alerta' : '' ?>"><span class="resumen-num"><?= $n_pendientes ?></span><span class="suave">por confirmar</span></div>
    <div class="tarjeta resumen"><span class="resumen-num"><?= $cfg['ia'] ? '🤖' : '—' ?></span><span class="suave"><?= $cfg['ia'] ? 'Tu agente agenda solo' : 'Agente sin agendar' ?></span></div>
</div>

<!-- Nueva cita -->
<div id="nueva" class="tarjeta" <?= isset($_GET['nueva']) ? '' : 'hidden' ?>>
    <h3>Agendar cita</h3>
    <form method="post" class="formulario rejilla-form form-cita">
        <?= csrf_campo() ?><input type="hidden" name="accion" value="crear"><input type="hidden" name="volver_a" value="citas.php">
        <label>Contacto
            <select name="contacto_id" data-contacto>
                <option value="">Elige un contacto…</option>
                <option value="0">+ Contacto nuevo</option>
                <?php foreach ($contactos as $c): ?>
                    <option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $pre_contacto ? ' selected' : '' ?>><?= h((trim((string)$c['nombre']) ?: 'Sin nombre') . ($c['telefono'] ? ' · ' . $c['telefono'] : '')) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="solo-nuevo" hidden>Nombre del contacto nuevo<input name="nuevo_nombre" maxlength="100"></label>
        <label class="solo-nuevo" hidden>Teléfono (con código de país)<input name="nuevo_telefono" placeholder="584141234567" inputmode="tel"></label>
        <label>Horario
            <select name="hueco" data-hueco>
                <?= opciones_huecos($huecos) ?>
                <option value="otro"<?= $huecos ? '' : ' selected' ?>>Otra fecha u hora…</option>
            </select>
        </label>
        <label class="solo-otro" hidden>Fecha<input type="date" name="fecha" value="<?= date('Y-m-d') ?>"></label>
        <label class="solo-otro" hidden>Hora<input type="time" name="hora" step="300" value="<?= h($cfg['desde']) ?>"></label>
        <label>Duración (minutos)<input type="number" name="duracion" value="<?= (int)$cfg['duracion'] ?>" min="5" max="600" step="5"></label>
        <label>Motivo<input name="motivo" maxlength="150" placeholder="Ej: Consulta inicial"></label>
        <label>Estado<select name="estado"><option>Confirmada</option><option>Pendiente</option></select></label>
        <label class="ancho">Notas<textarea name="notas" rows="2"></textarea></label>
        <div class="ancho"><button class="btn" type="submit">Agendar cita</button></div>
    </form>
</div>

<!-- Horario y agente -->
<div id="horario" class="tarjeta" hidden>
    <h3>Horario de citas y agente</h3>
    <form method="post" class="formulario">
        <?= csrf_campo() ?><input type="hidden" name="accion" value="horario">
        <label class="interruptor">
            <input type="checkbox" name="agenda_ia" value="1" <?= $cfg['ia'] ? 'checked' : '' ?>>
            <span class="interruptor-bola"></span>
            <span><b>Mi agente agenda citas solo</b> por WhatsApp y la web, usando solo los horarios libres de abajo</span>
        </label>
        <label>Las citas que agenda tu agente quedan
            <select name="ia_estado">
                <option value="Confirmada"<?= $cfg['ia_estado'] === 'Confirmada' ? ' selected' : '' ?>>Confirmadas (el cliente sale con su cita lista)</option>
                <option value="Pendiente"<?= $cfg['ia_estado'] === 'Pendiente' ? ' selected' : '' ?>>Pendientes (el horario queda apartado y tú las confirmas)</option>
            </select>
        </label>
        <div>
            <span class="etiqueta-campo">Días de atención</span>
            <div class="dias-semana">
                <?php foreach (DIAS_ES as $n => $dia): ?>
                    <label class="dia-casilla"><input type="checkbox" name="dias[]" value="<?= $n ?>" <?= in_array($n, $cfg['dias'], true) ? 'checked' : '' ?>><span><?= h(ucfirst(mb_substr($dia, 0, 3))) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="rejilla-form">
            <label>Abre a las<input type="time" name="desde" value="<?= h($cfg['desde']) ?>" required></label>
            <label>Cierra a las<input type="time" name="hasta" value="<?= h($cfg['hasta']) ?>" required></label>
            <label>Duración de cada cita
                <select name="duracion">
                    <?php foreach (array_unique([15, 20, 30, 45, 60, 90, 120, $cfg['duracion']]) as $m): ?>
                        <option value="<?= $m ?>"<?= $m === $cfg['duracion'] ? ' selected' : '' ?>><?= $m ?> minutos</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Descanso desde <span class="ayuda">(opcional, ej. almuerzo)</span><input type="time" name="descanso_desde" value="<?= h($cfg['descanso_desde']) ?>"></label>
            <label>Descanso hasta<input type="time" name="descanso_hasta" value="<?= h($cfg['descanso_hasta']) ?>"></label>
            <label>Se puede agendar con
                <select name="anticipacion">
                    <?php foreach ([0 => 'Sin anticipación', 1 => '1 hora de anticipación', 2 => '2 horas de anticipación', 4 => '4 horas de anticipación',
                                       12 => '12 horas de anticipación', 24 => '1 día de anticipación', 48 => '2 días de anticipación'] as $v => $t): ?>
                        <option value="<?= $v ?>"<?= $v === $cfg['anticipacion'] ? ' selected' : '' ?>><?= h($t) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Ofrecer horarios hasta
                <select name="adelante">
                    <?php foreach ([7, 14, 21, 30, 60] as $v): ?>
                        <option value="<?= $v ?>"<?= $v === $cfg['adelante'] ? ' selected' : '' ?>><?= $v ?> días adelante</option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <p class="suave chico">Tu agente solo ofrece y reserva horarios libres dentro de este horario: nunca agenda dos citas a la misma hora.
            Las citas que agregas tú a mano sí pueden ir fuera de horario.</p>
        <button class="btn" type="submit">Guardar horario</button>
    </form>
</div>

<?php if ($detalle):
    $ts = strtotime($detalle['inicio']);
    $rec = enlace_recordatorio($detalle);
    $vd = $aqui . '&id=' . (int)$detalle['id'];
    $activa = in_array($detalle['estado'], ESTADOS_CITA_ACTIVOS, true); ?>
<section class="tarjeta cita-detalle cita-<?= clase_estado($detalle['estado']) ?>">
    <div class="cita-detalle-cabeza">
        <div>
            <h2><?= h(cuando_cita($detalle['inicio'])) ?></h2>
            <div class="conv-etiquetas conv-fila"><?= etiqueta_estado($detalle['estado']) ?>
                <span class="suave chico"><?= (int)$detalle['duracion'] ?> min · hasta las <?= h(hora_bonita($ts + (int)$detalle['duracion'] * 60)) ?>
                    · <?= $detalle['origen'] === 'IA' ? '🤖 La agendó ' . h(nombre_agente()) : 'Agendada a mano' ?></span></div>
        </div>
        <a class="btn-texto" href="<?= h($aqui) ?>">✕ Cerrar</a>
    </div>
    <p><b>Contacto:</b> <a href="conversacion.php?id=<?= (int)$detalle['contacto_id'] ?>"><?= h(nombre_cita($detalle)) ?></a>
        <?= $detalle['telefono'] ? '<span class="suave">· ' . h($detalle['telefono']) . '</span>' : '' ?></p>
    <p><b>Motivo:</b> <?= h($detalle['motivo']) ?></p>
    <?php if (trim((string)$detalle['notas']) !== ''): ?><p><b>Notas:</b> <?= nl2br(h($detalle['notas'])) ?></p><?php endif; ?>
    <div class="acciones">
        <?php if ($detalle['estado'] === 'Pendiente') echo boton_estado((int)$detalle['id'], 'Confirmada', '✓ Confirmar', $vd, 'btn btn-chico'); ?>
        <?php if ($activa): ?>
            <?= boton_estado((int)$detalle['id'], 'Completada', '✔ Asistió', $vd) ?>
            <?= boton_estado((int)$detalle['id'], 'No asistió', 'No asistió', $vd) ?>
            <?= boton_estado((int)$detalle['id'], 'Cancelada', 'Cancelar cita', $vd, 'btn btn-sec btn-chico peligro') ?>
        <?php else: ?>
            <?= boton_estado((int)$detalle['id'], 'Confirmada', '↺ Reactivar', $vd) ?>
        <?php endif; ?>
        <?php if ($rec && $activa): ?><a class="btn btn-wa btn-chico btn-auto" href="<?= h($rec) ?>" target="_blank" rel="noopener">Recordar por WhatsApp</a><?php endif; ?>
    </div>
    <details class="editar-cita">
        <summary>Reprogramar o editar</summary>
        <form method="post" class="formulario rejilla-form">
            <?= csrf_campo() ?><input type="hidden" name="accion" value="editar"><input type="hidden" name="id" value="<?= (int)$detalle['id'] ?>">
            <input type="hidden" name="volver_a" value="<?= h($vd) ?>">
            <label>Fecha<input type="date" name="fecha" value="<?= h(date('Y-m-d', $ts)) ?>" required></label>
            <label>Hora<input type="time" name="hora" step="300" value="<?= h(date('H:i', $ts)) ?>" required></label>
            <label>Duración (minutos)<input type="number" name="duracion" value="<?= (int)$detalle['duracion'] ?>" min="5" max="600" step="5"></label>
            <label class="ancho">Motivo<input name="motivo" maxlength="150" value="<?= h($detalle['motivo']) ?>"></label>
            <label class="ancho">Notas<textarea name="notas" rows="2"><?= h($detalle['notas']) ?></textarea></label>
            <div class="ancho acciones"><button class="btn" type="submit">Guardar cambios</button></div>
        </form>
        <form method="post" onsubmit="return confirm('¿Eliminar esta cita? No se puede deshacer. (Si solo no va a venir, mejor márcala como cancelada.)')">
            <?= csrf_campo() ?><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="id" value="<?= (int)$detalle['id'] ?>">
            <input type="hidden" name="volver_a" value="<?= h($aqui) ?>">
            <button class="btn-texto peligro" type="submit">Eliminar cita</button>
        </form>
    </details>
</section>
<?php endif; ?>

<div class="buscador">
    <div class="pestanas">
        <a href="citas.php" class="<?= $vista === 'semana' ? 'activo' : '' ?>">Semana</a>
        <a href="citas.php?vista=lista" class="<?= $vista === 'lista' ? 'activo' : '' ?>">Lista</a>
    </div>
    <?php if ($vista === 'semana'):
        $dom = strtotime('+6 day', $lunes);
        $rango = date('j', $lunes) . (date('n', $lunes) !== date('n', $dom) ? ' de ' . MESES_ES[(int)date('n', $lunes)] : '')
            . ' al ' . date('j', $dom) . ' de ' . MESES_ES[(int)date('n', $dom)] . ' ' . date('Y', $dom); ?>
        <div class="semana-nav">
            <a class="btn btn-sec btn-chico" href="citas.php?semana=<?= date('Y-m-d', strtotime('-7 day', $lunes)) ?>">←</a>
            <a class="btn btn-sec btn-chico" href="citas.php">Hoy</a>
            <a class="btn btn-sec btn-chico" href="citas.php?semana=<?= date('Y-m-d', strtotime('+7 day', $lunes)) ?>">→</a>
            <b><?= h($rango) ?></b>
        </div>
    <?php else: ?>
        <div class="pestanas">
            <?php foreach (['proximas' => 'Próximas', 'pasadas' => 'Pasadas', 'canceladas' => 'Canceladas'] as $k => $t): ?>
                <a href="citas.php?vista=lista&filtro=<?= $k ?>" class="<?= $filtro === $k ? 'activo' : '' ?>"><?= $t ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($vista === 'semana'): ?>
<div class="semana">
    <?php for ($i = 0; $i < 7; $i++):
        $dia = strtotime("+$i day", $lunes);
        $fecha = date('Y-m-d', $dia);
        $del_dia = array_filter($citas, fn($ci) => substr($ci['inicio'], 0, 10) === $fecha);
        $abierto = in_array((int)date('N', $dia), $cfg['dias'], true);
        $libres = count($huecos[$fecha] ?? []); ?>
    <div class="dia<?= $fecha === date('Y-m-d') ? ' dia-hoy' : '' ?><?= $abierto ? '' : ' dia-cerrado' ?>">
        <div class="dia-cabeza"><span><?= h(ucfirst(mb_substr(DIAS_ES[(int)date('N', $dia)], 0, 3))) ?> <b><?= date('j', $dia) ?></b></span>
            <?php if ($libres): ?><span class="chico" title="Horarios libres"><?= $libres ?> libre<?= $libres === 1 ? '' : 's' ?></span><?php endif; ?></div>
        <?php foreach ($del_dia as $ci) echo chip_cita($ci, $qs); ?>
        <?php if (!$del_dia): ?><span class="suave chico dia-vacio"><?= $abierto ? 'Sin citas' : 'Cerrado' ?></span><?php endif; ?>
    </div>
    <?php endfor; ?>
</div>
<?php elseif (!$citas): ?>
    <div class="vacio"><div class="vacio-icono">📅</div>
        <p><b><?= ['proximas' => 'No tienes citas próximas.', 'pasadas' => 'Todavía no hay citas pasadas.', 'canceladas' => 'No hay citas canceladas.'][$filtro] ?></b></p>
        <p class="suave">Agéndalas a mano o deja que tu agente las reserve por WhatsApp y la web.</p></div>
<?php else:
    $grupos = [];
    foreach ($citas as $ci) $grupos[substr($ci['inicio'], 0, 10)][] = $ci; ?>
    <div class="lista-citas">
    <?php foreach ($grupos as $fecha => $grupo): ?>
        <h3 class="lista-dia"><?= h(strtok(cuando_cita($fecha . ' 00:00:00'), ',')) ?></h3>
        <?php foreach ($grupo as $ci): $ts = strtotime($ci['inicio']); ?>
        <a class="cita-fila cita-<?= clase_estado($ci['estado']) ?>" href="citas.php?<?= h($qs) ?>&id=<?= (int)$ci['id'] ?>">
            <span class="cita-hora"><?= h(hora_bonita($ts)) ?></span>
            <span class="cita-fila-centro"><b><?= h(nombre_cita($ci)) ?></b> <span class="suave">· <?= h($ci['motivo']) ?></span></span>
            <?= $ci['origen'] === 'IA' ? '<span title="La agendó tu agente">🤖</span>' : '' ?>
            <?= etiqueta_estado($ci['estado']) ?>
        </a>
        <?php endforeach; ?>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<script>
(function () {
    document.querySelectorAll('[data-abrir]').forEach(function (b) {
        b.addEventListener('click', function () {
            var el = document.getElementById(b.getAttribute('data-abrir'));
            el.hidden = !el.hidden;
            if (!el.hidden) el.scrollIntoView({behavior: 'smooth', block: 'start'});
        });
    });
    document.querySelectorAll('form.form-cita').forEach(function (f) {
        var hueco = f.querySelector('[data-hueco]'), cont = f.querySelector('[data-contacto]');
        function sync() {
            f.querySelectorAll('.solo-otro').forEach(function (e) { e.hidden = hueco.value !== 'otro'; });
            if (cont) f.querySelectorAll('.solo-nuevo').forEach(function (e) { e.hidden = cont.value !== '0'; });
        }
        hueco.addEventListener('change', sync);
        if (cont) cont.addEventListener('change', sync);
        sync();
    });
})();
</script>
<?php pie();
