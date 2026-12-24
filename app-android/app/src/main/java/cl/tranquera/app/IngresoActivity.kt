package cl.tranquera.app

import android.app.Activity
import android.content.Intent
import android.os.Bundle
import android.text.InputType
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import org.json.JSONObject

/** Ingreso con correo y clave, o creación de la clave con el código de administración. */
class IngresoActivity : Activity() {
    private lateinit var api: Api
    private lateinit var correo: EditText
    private lateinit var clave: EditText
    private lateinit var servidor: EditText
    private lateinit var enviar: Button
    private var activando = false

    override fun onCreate(estado: Bundle?) {
        super.onCreate(estado)
        api = Api(this)
        if (api.sesion.token != null) {
            entrar()
            return
        }
        setContentView(R.layout.ingreso)
        correo = findViewById(R.id.correo)
        clave = findViewById(R.id.clave)
        servidor = findViewById(R.id.servidor)
        enviar = findViewById(R.id.enviar)
        servidor.setText(api.sesion.servidor)
        enviar.setOnClickListener { enviar() }
        findViewById<Button>(R.id.cambiar).setOnClickListener { modo(!activando) }
        modo(estado?.getBoolean("activando") ?: false)
    }

    override fun onSaveInstanceState(salida: Bundle) {
        super.onSaveInstanceState(salida)
        salida.putBoolean("activando", activando)
    }

    private fun modo(activar: Boolean) {
        activando = activar
        texto(R.id.titulo, if (activar) R.string.activar_titulo else R.string.ingreso_titulo)
        texto(R.id.etiquetaCorreo, if (activar) R.string.codigo else R.string.correo)
        texto(R.id.etiquetaClave, if (activar) R.string.clave_nueva else R.string.clave)
        texto(R.id.enviar, if (activar) R.string.guardar_clave else R.string.ingresar)
        texto(R.id.cambiar, if (activar) R.string.ya_tengo_clave else R.string.tengo_codigo)
        correo.inputType = InputType.TYPE_CLASS_TEXT or
            if (activar) InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS else InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS
        avisar(null)
    }

    private fun enviar() {
        val direccion = servidor.text.toString().trim().trimEnd('/')
        if (!Regex("https?://[^\\s/]+").matches(direccion)) {
            avisar(getString(R.string.error_direccion))
            return
        }
        api.sesion.servidor = direccion
        ocupado(true)
        val datos = JSONObject().put("clave", clave.text.toString())
        val falla = { e: ApiError ->
            ocupado(false)
            avisar(e.message)
        }
        if (activando) {
            api.pedir("activar", datos.put("codigo", correo.text.toString()), falla) {
                ocupado(false)
                correo.text = null
                clave.text = null
                modo(false)
                avisar(getString(R.string.clave_guardada), error = false)
            }
        } else {
            api.pedir("sesion", datos.put("correo", correo.text.toString()), falla) {
                api.sesion.token = it.getString("token")
                entrar()
            }
        }
    }

    private fun entrar() {
        startActivity(Intent(this, PrincipalActivity::class.java))
        finish()
    }

    private fun ocupado(si: Boolean) {
        enviar.isEnabled = !si
        texto(R.id.enviar, if (si) R.string.espera else if (activando) R.string.guardar_clave else R.string.ingresar)
    }

    private fun avisar(texto: String?, error: Boolean = true) {
        findViewById<TextView>(R.id.mensaje).apply {
            text = texto
            setTextColor(getColor(if (error) R.color.rojo else R.color.azul))
            visibility = if (texto.isNullOrEmpty()) View.GONE else View.VISIBLE
        }
    }

    private fun texto(id: Int, recurso: Int) = findViewById<TextView>(id).setText(recurso)
}
