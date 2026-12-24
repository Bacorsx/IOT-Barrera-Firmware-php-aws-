package cl.tranquera.app

import android.app.Activity
import android.app.AlertDialog
import android.app.DatePickerDialog
import android.app.TimePickerDialog
import android.content.Intent
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.view.View
import android.widget.ArrayAdapter
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.Spinner
import android.widget.TextView
import org.json.JSONArray
import org.json.JSONObject
import java.time.LocalDateTime

/** Tres vistas: abrir la barrera, invitar visitas y revisar los accesos. */
class PrincipalActivity : Activity() {
    private enum class Vista(val boton: Int) { ABRIR(R.id.verAbrir), VISITAS(R.id.verVisitas), ACCESOS(R.id.verAccesos) }

    private lateinit var api: Api
    private lateinit var estado: TextView
    private lateinit var lista: LinearLayout
    private lateinit var formulario: View
    private val reloj = Handler(Looper.getMainLooper())
    private var vista = Vista.ABRIR
    private var invitables = emptyList<JSONObject>()
    private var llega: LocalDateTime = Fechas.ahora()
    private var vuelta = 0 // descarta respuestas de una vista que ya se cambió

    override fun onCreate(guardado: Bundle?) {
        super.onCreate(guardado)
        api = Api(this)
        setContentView(R.layout.principal)
        estado = findViewById(R.id.estado)
        lista = findViewById(R.id.lista)
        formulario = findViewById(R.id.formulario)
        vista = Vista.values()[guardado?.getInt("vista") ?: 0]
        Vista.values().forEach { v ->
            findViewById<Button>(v.boton).setOnClickListener {
                vista = v
                cargar()
            }
        }
        findViewById<Button>(R.id.salir).setOnClickListener { salir() }
        findViewById<Button>(R.id.acerca).setOnClickListener {
            AlertDialog.Builder(this).setMessage(R.string.creditos).setPositiveButton(R.string.listo, null).show()
        }
        findViewById<Button>(R.id.llega).setOnClickListener { elegirLlegada() }
        findViewById<Button>(R.id.crear).setOnClickListener { crearPase() }
    }

    override fun onStart() {
        super.onStart()
        cargar()
    }

    override fun onStop() {
        super.onStop()
        reloj.removeCallbacksAndMessages(null)
    }

    override fun onSaveInstanceState(salida: Bundle) {
        super.onSaveInstanceState(salida)
        salida.putInt("vista", vista.ordinal)
    }

    private fun cargar() {
        vuelta++
        reloj.removeCallbacksAndMessages(null)
        Vista.values().forEach { findViewById<Button>(it.boton).isSelected = it == vista }
        formulario.visibility = View.GONE
        lista.removeAllViews()
        decir(getString(R.string.espera))
        pedir("yo") { yo ->
            findViewById<TextView>(R.id.nombre).text = yo.getString("nombre")
            val unidades = yo.getJSONArray("unidades").objetos()
            invitables = unidades.filter { it.getBoolean("puede_invitar") }
            when {
                yo.getString("rol") != "COMUNIDAD" -> decir(getString(R.string.solo_comunidad))
                vista == Vista.ABRIR -> mostrarAbrir(unidades, yo.getBoolean("barrera_conectada"))
                vista == Vista.VISITAS -> mostrarVisitas()
                else -> mostrarAccesos()
            }
        }
    }

    // ---- Abrir

    private fun mostrarAbrir(unidades: List<JSONObject>, conectada: Boolean) {
        when {
            unidades.isEmpty() -> decir(getString(R.string.sin_unidades))
            conectada -> decir(getString(R.string.barrera_conectada))
            else -> decir(getString(R.string.barrera_sin_conexion), error = true)
        }
        unidades.forEach { u ->
            val codigo = u.getString("codigo")
            if (u.getBoolean("puede_entrar")) {
                val boton = layoutInflater.inflate(R.layout.fila, lista, false)
                boton.findViewById<TextView>(R.id.linea1).text = codigo
                boton.findViewById<TextView>(R.id.linea2).apply {
                    if (u.isNull("hasta")) visibility = View.GONE
                    else text = getString(R.string.contrato_hasta, Fechas.mostrarDia(u.getString("hasta")))
                }
                boton.findViewById<Button>(R.id.accion).apply {
                    visibility = View.VISIBLE
                    text = getString(R.string.abrir_para, codigo)
                    isEnabled = conectada
                    setBackgroundResource(R.drawable.boton)
                    setTextColor(getColor(R.color.blanco))
                    minimumHeight = (72 * resources.displayMetrics.density).toInt()
                    setOnClickListener { confirmarApertura(this, u.getInt("id"), codigo) }
                }
                lista.addView(boton)
            } else if (u.getBoolean("arrendada")) {
                fila(getString(R.string.arrendada, codigo, u.getInt("entradas_semana")), "")
            }
        }
    }

    private fun confirmarApertura(boton: Button, unidad: Int, codigo: String) {
        AlertDialog.Builder(this)
            .setTitle(getString(R.string.abrir_para, codigo))
            .setMessage(R.string.confirma_abrir)
            .setNegativeButton(R.string.cancelar, null)
            .setPositiveButton(R.string.abrir) { _, _ -> abrir(boton, unidad) }
            .show()
    }

    private fun abrir(boton: Button, unidad: Int) {
        boton.isEnabled = false
        decir(getString(R.string.abriendo))
        val falla = { e: ApiError ->
            boton.isEnabled = true
            decir(e.message.orEmpty(), error = true)
        }
        pedir("abrir", JSONObject().put("unidad", unidad), falla) { r ->
            if (r.getBoolean("permitido")) {
                esperarBarrera(boton, r.getInt("orden"))
            } else {
                boton.isEnabled = true
                decir(getString(R.string.no_abre, r.getString("motivo")), error = true)
            }
        }
    }

    /** "Abierta" se muestra solo cuando la placa confirma, no cuando el servidor acepta la orden. */
    private fun esperarBarrera(boton: Button, orden: Int) {
        val falla = { _: ApiError ->
            boton.isEnabled = true
            decir(getString(R.string.sin_confirmar), error = true)
        }
        pedir("orden/$orden", null, falla) { r ->
            when (r.getString("estado")) {
                "ESPERANDO" -> reloj.postDelayed({ esperarBarrera(boton, orden) }, 1000)
                "ABIERTA" -> {
                    boton.isEnabled = true
                    decir(getString(R.string.abierta))
                }
                else -> {
                    boton.isEnabled = true
                    decir(getString(R.string.sin_confirmar), error = true)
                }
            }
        }
    }

    // ---- Visitas

    private fun mostrarVisitas() {
        if (invitables.isNotEmpty()) {
            formulario.visibility = View.VISIBLE
            llega = maxOf(llega, Fechas.ahora())
            findViewById<Button>(R.id.llega).text = Fechas.mostrar(llega)
            findViewById<Spinner>(R.id.unidad).adapter =
                ArrayAdapter(this, android.R.layout.simple_spinner_dropdown_item, invitables.map { it.getString("codigo") })
        }
        pedir("pases") { r ->
            val pases = r.getJSONArray("pases").objetos()
            decir(if (pases.isEmpty()) getString(R.string.sin_pases) else "")
            pases.forEach { p ->
                val detalle = listOf(
                    p.getString("unidad"),
                    "${Fechas.mostrar(p.getString("desde"))} a ${Fechas.mostrar(p.getString("hasta"))}",
                    p.getString("estado"),
                ).joinToString("\n")
                val anulable = p.getString("estado") in listOf("Vigente", "Programado")
                fila(p.getString("nombre"), detalle, if (anulable) R.string.anular else null) { confirmarAnulacion(p) }
            }
        }
    }

    private fun elegirLlegada() {
        val boton = findViewById<Button>(R.id.llega)
        DatePickerDialog(this, { _, anio, mes, dia ->
            TimePickerDialog(this, { _, hora, minuto ->
                llega = LocalDateTime.of(anio, mes + 1, dia, hora, minuto)
                boton.text = Fechas.mostrar(llega)
            }, llega.hour, llega.minute, true).show()
        }, llega.year, llega.monthValue - 1, llega.dayOfMonth).show()
    }

    private fun crearPase() {
        val unidad = invitables.getOrNull(findViewById<Spinner>(R.id.unidad).selectedItemPosition) ?: return
        val visita = findViewById<EditText>(R.id.visita)
        val patente = findViewById<EditText>(R.id.patente)
        val nombre = visita.text.toString().trim()
        val horas = longArrayOf(2, 4, 24, 72, 168)[findViewById<Spinner>(R.id.duracion).selectedItemPosition]
        val desde = llega
        val hasta = desde.plusHours(horas)
        val boton = findViewById<Button>(R.id.crear)
        boton.isEnabled = false
        val datos = JSONObject()
            .put("unidad", unidad.getInt("id"))
            .put("nombre", nombre)
            .put("patente", patente.text.toString())
            .put("desde", Fechas.paraEnviar(desde))
            .put("hasta", Fechas.paraEnviar(hasta))
            .put("usos", 1)
        val falla = { e: ApiError ->
            boton.isEnabled = true
            AlertDialog.Builder(this).setMessage(e.message).setPositiveButton(R.string.listo, null).show()
            Unit
        }
        pedir("pases", datos, falla) { r ->
            boton.isEnabled = true
            visita.text = null
            patente.text = null
            val codigo = r.getString("codigo").chunked(4).joinToString(" ")
            AlertDialog.Builder(this)
                .setTitle(getString(R.string.pase_creado, nombre))
                .setMessage(getString(R.string.pase_codigo, codigo))
                .setCancelable(false)
                .setPositiveButton(R.string.compartir) { _, _ ->
                    val texto = getString(R.string.pase_compartir, nombre, codigo, Fechas.mostrar(desde), Fechas.mostrar(hasta))
                    startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, texto), null))
                }
                .setNegativeButton(R.string.listo, null)
                .show()
            cargar()
        }
    }

    private fun confirmarAnulacion(pase: JSONObject) {
        AlertDialog.Builder(this)
            .setMessage(getString(R.string.confirma_anular, pase.getString("nombre")))
            .setNegativeButton(R.string.cancelar, null)
            .setPositiveButton(R.string.anular) { _, _ ->
                pedir("pases/${pase.getInt("id")}/anular", JSONObject()) { cargar() }
            }
            .show()
    }

    // ---- Accesos

    private fun mostrarAccesos() = pedir("accesos") { r ->
        val accesos = r.getJSONArray("accesos").objetos()
        decir(if (accesos.isEmpty()) getString(R.string.sin_accesos) else "")
        accesos.forEach { a ->
            val permitido = a.getString("resultado") == "PERMITIDO"
            val sentido = if (a.getString("sentido") == "ENTRADA") "Entrada" else "Salida"
            val unidad = if (a.isNull("unidad")) "" else ", ${a.getString("unidad")}"
            val autorizo = if (a.isNull("autorizo")) "" else "\nAutorizó ${a.getString("autorizo")}"
            val rechazo = if (permitido) "" else "\nRechazado: ${a.getString("regla")}"
            fila(
                if (a.isNull("persona")) sentido else a.getString("persona"),
                "$sentido$unidad, ${Fechas.mostrar(a.getString("ocurrido_en"))}$autorizo$rechazo",
                rojo = !permitido,
            )
        }
    }

    // ---- Comunes

    /** Pide datos para la vista actual. Sin sesión, vuelve al ingreso. */
    private fun pedir(ruta: String, cuerpo: JSONObject? = null, falla: ((ApiError) -> Unit)? = null, bien: (JSONObject) -> Unit) {
        val esta = vuelta
        api.pedir(ruta, cuerpo, { e ->
            when {
                e.estado == 401 -> cerrar()
                esta != vuelta -> Unit
                falla != null -> falla(e)
                else -> {
                    decir(e.message.orEmpty(), error = true)
                    fila("", "", R.string.reintentar) { cargar() }
                }
            }
        }) { if (esta == vuelta) bien(it) }
    }

    private fun fila(titulo: String, detalle: String, accion: Int? = null, rojo: Boolean = false, alTocar: () -> Unit = {}) {
        val v = layoutInflater.inflate(R.layout.fila, lista, false)
        listOf(R.id.linea1 to titulo, R.id.linea2 to detalle).forEach { (id, texto) ->
            v.findViewById<TextView>(id).apply {
                text = texto
                visibility = if (texto.isEmpty()) View.GONE else View.VISIBLE
            }
        }
        if (rojo) v.findViewById<TextView>(R.id.linea2).setTextColor(getColor(R.color.rojo))
        if (accion != null) {
            v.findViewById<Button>(R.id.accion).apply {
                visibility = View.VISIBLE
                setText(accion)
                setOnClickListener { alTocar() }
            }
        }
        lista.addView(v)
    }

    private fun decir(texto: String, error: Boolean = false) {
        estado.text = texto
        estado.setTextColor(getColor(if (error) R.color.rojo else R.color.tinta))
        estado.visibility = if (texto.isEmpty()) View.GONE else View.VISIBLE
    }

    private fun salir() = api.pedir("salir", JSONObject(), { cerrar() }) { cerrar() }

    private fun cerrar() {
        api.sesion.token = null
        startActivity(Intent(this, IngresoActivity::class.java))
        finish()
    }

    private fun JSONArray.objetos(): List<JSONObject> = List(length()) { getJSONObject(it) }
}
