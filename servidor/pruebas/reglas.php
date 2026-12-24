<?php
declare(strict_types=1);

// Reglas de acceso, con una hora fija. Cada bloque parte de un condominio pequeño y conocido.
require __DIR__ . '/preparar.php';
vaciar();

$t = new DateTimeImmutable('2026-12-24 10:00:00');
$persona = function (string $nombre, string $rol = 'COMUNIDAD') use ($t): Actor {
    $id = insertar('persona', ['nombre' => $nombre, 'apellido' => 'Prueba', 'creada_en' => sello($t)]);
    return new Actor(insertar('cuenta', ['persona_id' => $id, 'correo' => "$nombre@prueba.cl", 'rol' => $rol]), $id, $nombre, $rol, str_repeat('a', 64));
};
$admin = $persona('admin', 'ADMINISTRACION');
$conserje = $persona('conserje', 'CONSERJERIA');
$ana = $persona('ana');       // dueña de U1 y U2
$beto = $persona('beto');     // copropietario de U1
$carla = $persona('carla');   // arrienda U2
$dora = $persona('dora');     // arrendó U2 antes que Carla
$nadie = $persona('nadie');
$u1 = insertar('unidad', ['codigo' => 'U1', 'torre' => 'U']);
$u2 = insertar('unidad', ['codigo' => 'U2', 'torre' => 'U']);
$placa = insertar('equipo', ['codigo' => 'prueba', 'nombre' => 'Prueba', 'ultima_senal' => sello($t)]);
foreach ([[$ana, $u1, 50], [$beto, $u1, 50], [$ana, $u2, 100]] as [$q, $u, $p]) {
    insertar('propiedad', ['persona_id' => $q->personaId, 'unidad_id' => $u, 'porcentaje' => $p, 'desde' => '2024-01-01', 'registrada_por' => $admin->personaId]);
}
foreach ([[$dora, '2025-01-01', '2026-06-30'], [$carla, '2026-07-01', '2027-03-31']] as [$q, $desde, $hasta]) {
    insertar('ocupacion', ['persona_id' => $q->personaId, 'unidad_id' => $u2, 'tipo' => 'ARRIENDO', 'desde' => $desde, 'hasta' => $hasta, 'autorizada_por' => $ana->personaId]);
}
$tarjeta = function (Actor $q, string $numero) use ($t) {
    insertar('credencial', ['persona_id' => $q->personaId, 'tipo' => 'TARJETA', 'huella' => Accesos::huella($numero), 'creada_en' => sello($t)]);
    return Accesos::huella($numero);
};
[$hAna, $hBeto, $hCarla, $hDora, $hNadie] = [$tarjeta($ana, '00000001'), $tarjeta($beto, '00000002'), $tarjeta($carla, '00000003'), $tarjeta($dora, '00000004'), $tarjeta($nadie, '00000005')];
$regla = fn(string $h, string $cuando = '') => Accesos::decidirTarjeta($h, $cuando ? new DateTimeImmutable($cuando) : $t)['regla'];

echo "Entradas con tarjeta\n";
prueba('la dueña entra a la unidad donde no hay arriendo', Accesos::decidirTarjeta($hAna, $t)['unidad_id'] == $u1);
prueba('el copropietario también entra', $regla($hBeto) === 'VINCULO_VIGENTE');
$d = Accesos::decidirTarjeta($hCarla, $t);
prueba('quien arrienda entra y queda quién autorizó', $d['regla'] === 'VINCULO_VIGENTE' && $d['autorizado_por'] == $ana->personaId && $d['unidad_id'] == $u2);
prueba('el arriendo sirve hasta el último minuto', $regla($hCarla, '2027-03-31 23:59:59') === 'VINCULO_VIGENTE');
prueba('y termina al día siguiente', $regla($hCarla, '2027-04-01 00:00:00') === 'ARRIENDO_TERMINADO');
prueba('la arrendataria anterior no entra', $regla($hDora) === 'ARRIENDO_TERMINADO');
prueba('una persona sin unidad no entra', $regla($hNadie) === 'SIN_VINCULO');
prueba('una tarjeta desconocida no entra', $regla(Accesos::huella('FFFFFFFF')) === 'CREDENCIAL_DESCONOCIDA');
Gestion::activarTarjeta($admin, (int)valor('SELECT id FROM credencial WHERE huella = ?', [$hBeto]), false, $t);
prueba('una tarjeta desactivada no entra', $regla($hBeto) === 'CREDENCIAL_DESACTIVADA');
Gestion::activarPersona($admin, $beto->personaId, false, $t);
prueba('una persona desactivada no entra', $regla($hBeto) === 'PERSONA_DESACTIVADA');

echo "Apertura desde la app\n";
prueba('elige una unidad propia', Accesos::abrirDesdeApp($ana, $u1, $placa, $t)['permitido']);
prueba('la dueña no abre a nombre de la unidad arrendada', !Accesos::abrirDesdeApp($ana, $u2, $placa, $t)['permitido']);
prueba('no abre a nombre de una unidad ajena', !Accesos::abrirDesdeApp($carla, $u1, $placa, $t)['permitido']);
prueba('el rechazo guarda la unidad que se pidió', (int)valor('SELECT unidad_id FROM evento_acceso ORDER BY id DESC LIMIT 1') === $u1);
rechaza('sin señal de la placa no promete abrir', fn() => Accesos::abrirDesdeApp($ana, $u1, $placa, $t->modify('+16 seconds')), 503);

echo "Pases de visita\n";
$datos = fn(int $u, array $mas = []) => $mas + ['unidad' => $u, 'nombre' => 'Visita Uno', 'patente' => 'abcd-12', 'desde' => '2026-12-24T09:00', 'hasta' => '2026-12-24T14:00', 'usos' => 1];
rechaza('la dueña no invita a la unidad arrendada', fn() => Pases::crear($ana, $datos($u2), $t), 403);
rechaza('nadie invita a una unidad ajena', fn() => Pases::crear($carla, $datos($u1), $t), 403);
rechaza('administración no crea pases', fn() => Pases::crear($admin, $datos($u1), $t), 403);
rechaza('conserjería necesita a un responsable real', fn() => Pases::crear($conserje, $datos($u2, ['autoriza' => $ana->personaId]), $t), 403);
rechaza('un pase no dura más de 7 días', fn() => Pases::crear($carla, $datos($u2, ['hasta' => '2027-01-02T10:00']), $t), 400);
rechaza('un pase no dura más que el contrato', fn() => Pases::crear($carla, $datos($u2, ['desde' => '2027-03-30T10:00', 'hasta' => '2027-04-02T10:00']), $t), 400);
$p = Pases::crear($carla, $datos($u2), $t);
prueba('el código no queda guardado a la vista', !str_contains(json_encode(filas('SELECT * FROM pase_visita')), $p['codigo']));
rechaza('solo conserjería ingresa visitas', fn() => Pases::ingresar($carla, null, $p['codigo'], $placa, $t), 403);
$r = Pases::ingresar($conserje, null, $p['codigo'], $placa, $t);
prueba('conserjería ingresa la visita con su código', $r['permitido'] && $r['orden'] > 0);
prueba('el mismo código no sirve dos veces', !Pases::ingresar($conserje, null, $p['codigo'], $placa, $t)['permitido']);
rechaza('un código inventado no existe', fn() => Pases::ingresar($conserje, null, '00000000', $placa, $t), 404);
$v = Pases::dentro($conserje, $t)[0];
prueba('conserjería ve la patente mientras la visita está dentro', $v['patente'] === 'ABCD12');
prueba('administración la ve enmascarada', Pases::dentro($admin, $t)[0]['patente'] === '••••12');
prueba('la dueña no ve las visitas de quien arrienda', Pases::dentro($ana, $t) === []);
prueba('la salida se registra aunque la placa no responda', Pases::salir($conserje, $v['id'], $placa, $t->modify('+1 hour')) === null && Pases::dentro($conserje, $t) === []);
rechaza('una visita no sale dos veces', fn() => Pases::salir($conserje, $v['id'], $placa, $t), 409);
$p = Pases::crear($carla, $datos($u2, ['desde' => '2026-12-24T12:00']), $t);
prueba('un pase no sirve antes de su hora', Pases::ingresar($conserje, $p['id'], '', $placa, $t)['motivo'] === 'Pase antes de su horario');
rechaza('otra persona no anula un pase ajeno', fn() => Pases::anular($ana, $p['id'], '', $t), 404);
rechaza('administración anula solo con motivo', fn() => Pases::anular($admin, $p['id'], '', $t), 400);
Pases::anular($carla, $p['id'], '', $t);
prueba('un pase anulado no sirve', Pases::ingresar($conserje, $p['id'], '', $placa, $t)['motivo'] === 'Pase anulado');
$p = Pases::crear($carla, $datos($u2), $t);
$contrato = (int)valor('SELECT id FROM ocupacion WHERE persona_id = ?', [$carla->personaId]);
rechaza('la dueña no puede cortar el arriendo por su cuenta', fn() => Gestion::terminarOcupacion($ana, $contrato, $t), 403);
Gestion::terminarOcupacion($admin, $contrato, $t);
prueba('si termina el arriendo, sus pases dejan de valer', Pases::ingresar($conserje, $p['id'], '', $placa, $t)['motivo'] === 'Quien autorizó ya no tiene la unidad');
prueba('y la dueña recupera la unidad', in_array($u2, array_column(Vinculos::vigentes($ana->personaId, $t), 'unidad_id')));
consultar('UPDATE ocupacion SET revocada_en = NULL WHERE id = ?', [$contrato]);

echo "Quién ve cada acceso\n";
Accesos::registrar($placa, 'x-dora', 'ENTRADA', Accesos::decidirTarjeta($hDora, new DateTimeImmutable('2026-06-01 12:00')), new DateTimeImmutable('2026-06-01 12:00'), $t);
Accesos::registrar($placa, 'x-carla', 'ENTRADA', Accesos::decidirTarjeta($hCarla, $t), $t, $t);
$ve = fn(Actor $a, string $clave) => in_array((int)valor('SELECT id FROM evento_acceso WHERE clave_evento = ?', [$clave]), array_map('intval', array_column(Accesos::listar($a, $t, [], 200), 'id')), true);
prueba('Carla ve su acceso', $ve($carla, 'x-carla'));
prueba('Carla no ve los de la arrendataria anterior', !$ve($carla, 'x-dora'));
prueba('la dueña no ve los de la unidad arrendada', !$ve($ana, 'x-carla') && !$ve($ana, 'x-dora'));
prueba('conserjería ve solo los de hoy', $ve($conserje, 'x-carla') && !$ve($conserje, 'x-dora'));
prueba('administración ve todos', $ve($admin, 'x-carla') && $ve($admin, 'x-dora'));
$nombres = array_column(Accesos::listar($ana, $t, ['unidad' => 'U2'], 200), 'persona');
prueba('un filtro no amplía lo que se ve', $nombres !== [] && array_unique($nombres) === ['ana Prueba']);
rechaza('la ficha de una unidad ajena no existe', fn() => Gestion::unidad($carla, $u1, $t), 404);

echo "Unidades y dueños\n";
rechaza('los porcentajes no pasan de 100', fn() => Gestion::agregarDueno($admin, $u2, $nadie->personaId, 1, $t), 400);
rechaza('un dueño no agrega dueños', fn() => Gestion::agregarDueno($ana, $u2, $nadie->personaId, 1, $t), 403);
rechaza('dos arriendos no se cruzan', fn() => Gestion::agregarOcupacion($ana, $u2, $nadie->personaId, 'ARRIENDO', '2027-01-01', '2027-12-31', true, $t), 409);
rechaza('un arriendo necesita término', fn() => Gestion::agregarOcupacion($ana, $u1, $nadie->personaId, 'ARRIENDO', '2027-01-01', '', true, $t), 400);
rechaza('nadie registra arriendos en unidad ajena', fn() => Gestion::agregarOcupacion($carla, $u1, $nadie->personaId, 'RESIDENTE', '2027-01-01', '', true, $t), 404);
rechaza('una comunidad no crea personas', fn() => Gestion::crearPersona($ana, 'X', 'Y', '', 'ADMINISTRACION', $t), 403);
rechaza('una comunidad no abre a mano', fn() => Accesos::abrirManual($ana, $placa, 'ENTRADA', null, 'porque sí', $t), 403);
rechaza('conserjería debe dar un motivo', fn() => Accesos::abrirManual($conserje, $placa, 'ENTRADA', null, ' ', $t), 400);

echo "Cuentas\n";
$codigo = Cuentas::crearCodigo($admin, $ana->cuentaId, $t);
rechaza('una clave corta no sirve', fn() => Cuentas::activar($codigo, 'corta', '1', $t), 400);
rechaza('un código vencido no sirve', fn() => Cuentas::activar($codigo, 'clave-larga-1', '1', $t->modify('+49 hours')), 400);
Cuentas::activar($codigo, 'clave-larga-1', '1', $t);
rechaza('un código no sirve dos veces', fn() => Cuentas::activar($codigo, 'clave-larga-2', '1', $t), 400);
$token = Cuentas::ingresar('ANA@prueba.cl', 'clave-larga-1', 'WEB', '1', $t);
prueba('la sesión identifica a la persona', Cuentas::actor($token, $t)?->personaId === $ana->personaId);
prueba('la sesión web termina a las 12 horas', Cuentas::actor($token, $t->modify('+12 hours')) === null);
for ($i = 0; $i < 5; $i++) {
    try {
        Cuentas::ingresar('ana@prueba.cl', 'mala', 'WEB', '1', $t);
    } catch (Aviso) {
    }
}
rechaza('tras 5 fallos espera, aun con la clave correcta', fn() => Cuentas::ingresar('ana@prueba.cl', 'clave-larga-1', 'WEB', '1', $t), 429);
prueba('y después puede volver', strlen(Cuentas::ingresar('ana@prueba.cl', 'clave-larga-1', 'WEB', '1', $t->modify('+16 minutes'))) === 64);
Gestion::activarPersona($admin, $ana->personaId, false, $t);
prueba('desactivar a la persona cierra sus sesiones', Cuentas::actor($token, $t) === null);

echo "Retención\n";
$antes = (int)valor('SELECT COUNT(*) FROM evento_acceso');
$r = Gestion::purgar($t);
prueba('el detalle de más de 90 días pasa a totales', $r['eventos'] === 1 && (int)valor('SELECT SUM(cantidad) FROM acceso_diario') === 1 && (int)valor('SELECT COUNT(*) FROM evento_acceso') === $antes - 1);
Gestion::purgar($t->modify('+31 days'));
prueba('las visitas pierden nombre y patente a los 30 días', (int)valor("SELECT COUNT(*) FROM pase_visita WHERE nombre <> 'Visita' OR patente IS NOT NULL") === 0);

cerrarPruebas();
