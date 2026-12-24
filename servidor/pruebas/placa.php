<?php
declare(strict_types=1);

// Protocolo de la placa: firma, repeticiones, órdenes y cola sin conexión.
require __DIR__ . '/preparar.php';
vaciar();

$t = new DateTimeImmutable('2026-12-24 10:00:00');
$admin = insertar('persona', ['nombre' => 'Admin', 'apellido' => 'Prueba', 'creada_en' => sello($t)]);
$cuenta = insertar('cuenta', ['persona_id' => $admin, 'correo' => 'admin@prueba.cl', 'rol' => 'ADMINISTRACION']);
$actor = new Actor($cuenta, $admin, 'Admin', 'ADMINISTRACION', str_repeat('a', 64));
$ana = insertar('persona', ['nombre' => 'Ana', 'apellido' => 'Prueba', 'creada_en' => sello($t)]);
$unidad = insertar('unidad', ['codigo' => 'U1', 'torre' => 'U']);
insertar('ocupacion', ['persona_id' => $ana, 'unidad_id' => $unidad, 'tipo' => 'ARRIENDO', 'desde' => '2026-01-01', 'hasta' => '2026-12-31', 'autorizada_por' => $admin]);
$huella = Accesos::huella('04A1B2C3');
insertar('credencial', ['persona_id' => $ana, 'tipo' => 'TARJETA', 'huella' => $huella, 'creada_en' => sello($t)]);
$id = insertar('equipo', ['codigo' => 'placa-1', 'nombre' => 'Prueba']);
$equipo = fila('SELECT * FROM equipo WHERE id = ?', [$id]);
$clave = Placa::clave($equipo);
$n = 0;
$pedir = function (string $ruta, array $datos, ?DateTimeImmutable $cuando = null, ?int $contador = null, ?string $firma = null) use (&$n, $clave, $t): array {
    $c = (string)($contador ?? ++$n);
    $cuerpo = http_build_query($datos);
    $r = Placa::atender($ruta, ['equipo' => 'placa-1', 'contador' => $c, 'firma' => $firma ?? Placa::firma($clave, $ruta, $c, $cuerpo)], $cuerpo, $cuando ?? $t);
    $r['valida'] = $r['firma'] !== null && hash_equals(Placa::firma($clave, ...($ruta === 'hola' ? ['hola', $datos['azar']] : ['respuesta', $c]), ...[$r['cuerpo']]), $r['firma']);
    return $r;
};

echo "Firma y repeticiones\n";
prueba('una firma falsa se rechaza', $pedir('latido', [], null, 1, str_repeat('0', 64))['estado'] === 401);
$r = $pedir('latido', ['estado' => 'CERRADA', 'firmware' => '2.0']);
prueba('un latido firmado se acepta y la respuesta viene firmada', $r['estado'] === 200 && $r['valida']);
prueba('un mensaje repetido se rechaza', $pedir('latido', [], null, $n)['estado'] === 409);
$r = $pedir('hola', ['azar' => 'abc'], null, 0);
prueba('tras reiniciarse, la placa recupera el contador', $r['valida'] && str_contains($r['cuerpo'], "contador=$n\n"));

echo "Entradas\n";
$evento = ['evento' => '0a1b2c3d-1', 'huella' => $huella];
prueba('una tarjeta vigente abre', str_contains($pedir('acceso', $evento)['cuerpo'], 'abre=1'));
$pedir('acceso', $evento);
prueba('un reintento no duplica el registro', (int)valor('SELECT COUNT(*) FROM evento_acceso') === 1);
prueba('otra tarjeta no abre', str_contains($pedir('acceso', ['evento' => '0a1b2c3d-2', 'huella' => str_repeat('f', 64)])['cuerpo'], 'abre=0'));
$columnas = json_encode(filas('SELECT * FROM evento_acceso')) . json_encode(filas('SELECT * FROM credencial'));
prueba('el número de la tarjeta no se guarda', !str_contains(strtoupper($columnas), '04A1B2C3'));

echo "Órdenes\n";
$ev = (int)valor('SELECT MIN(id) FROM evento_acceso');
$orden = Placa::ordenar($id, $ev, $t);
prueba('la orden llega en el latido', str_contains($pedir('latido', [])['cuerpo'], "abrir=$orden\n"));
prueba('y se entrega una sola vez', !str_contains($pedir('latido', [])['cuerpo'], 'abrir='));
$pedir('latido', ['hechas' => (string)$orden]);
prueba('la placa confirma que abrió', valor('SELECT confirmada_en FROM orden_equipo WHERE id = ?', [$orden]) !== null);
Placa::ordenar($id, $ev, $t);
prueba('una orden vencida no abre después', !str_contains($pedir('latido', [], $t->modify('+11 seconds'))['cuerpo'], 'abrir='));

echo "Sin conexión\n";
$lista = $pedir('lista', [])['cuerpo'];
prueba('la lista trae la huella con su término', str_contains($lista, substr($huella, 0, 32) . ',' . (new DateTimeImmutable('2026-12-31 23:59:59'))->getTimestamp()));
prueba('la lista no trae nombres ni huellas completas', !str_contains($lista, 'Ana') && !str_contains($lista, $huella));
preg_match('/version=(\w+)/', $lista, $v1);
Gestion::activarPersona($actor, $ana, false, $t);
prueba('desactivar a alguien cambia la versión de la lista', !str_contains($pedir('latido', [])['cuerpo'], "lista=$v1[1]"));
$pendiente = ['evento' => '0a1b2c3d-3', 'huella' => $huella, 'abrio' => '1', 'hora' => (string)$t->modify('+5 minutes')->getTimestamp()];
$pedir('pendiente', $pendiente, $t->modify('+1 hour'));
$e = fila("SELECT * FROM evento_acceso WHERE clave_evento = '0a1b2c3d-3'");
prueba('una entrada que ya no correspondía queda señalada', $e['regla'] === 'LISTA_DESACTUALIZADA' && $e['sin_conexion'] == 1);
prueba('con la hora en que ocurrió', $e['ocurrido_en'] === sello($t->modify('+5 minutes')));
$pedir('pendiente', ['tipo' => 'boton', 'evento' => '0a1b2c3d-4', 'hora' => '0'], $t->modify('+1 hour'));
prueba('el botón de salida se registra', valor("SELECT regla FROM evento_acceso WHERE clave_evento = '0a1b2c3d-4'") === 'SALIDA_LIBRE');
$pedir('latido', [], $t->modify('+2 hours'));
prueba('el corte queda registrado', (int)valor('SELECT COUNT(*) FROM corte_equipo') === 1);

echo "Emergencia y clave\n";
Placa::emergencia($actor, $id, true, $t);
prueba('la emergencia llega a la placa', str_contains($pedir('latido', [])['cuerpo'], 'emergencia=1'));
$nueva = Placa::renovarClave($actor, $id, $t);
prueba('al renovar la clave, la anterior no sirve', $nueva !== $clave && $pedir('latido', [])['estado'] === 401);

cerrarPruebas();
