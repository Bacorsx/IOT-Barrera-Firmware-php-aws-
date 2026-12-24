package cl.tranquera.app

import android.app.Activity
import android.content.Context
import android.os.Handler
import android.os.Looper
import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.Executors

/** Error con un texto que se puede mostrar tal cual. */
class ApiError(mensaje: String, val estado: Int) : Exception(mensaje)

/** Dirección del servidor y sesión. La app nunca guarda la clave. */
class Sesion(contexto: Context) {
    private val datos = contexto.getSharedPreferences("sesion", Context.MODE_PRIVATE)

    var servidor: String
        get() = datos.getString("servidor", null) ?: "http://10.0.2.2:8080" // el computador, visto desde el emulador
        set(valor) = datos.edit().putString("servidor", valor).apply()

    var token: String?
        get() = datos.getString("token", null)
        set(valor) = datos.edit().putString("token", valor).apply()
}

/**
 * Habla con el servidor. Los permisos se deciden allá: la app no envía quién es
 * la persona ni qué rol tiene, solo su sesión.
 */
class Api(private val pantalla: Activity) {
    val sesion = Sesion(pantalla)

    fun pedir(ruta: String, cuerpo: JSONObject? = null, falla: (ApiError) -> Unit, bien: (JSONObject) -> Unit) {
        val servidor = sesion.servidor
        val token = sesion.token
        hilo.execute {
            val resultado = runCatching { enviar("$servidor/api/$ruta", token, cuerpo) }
            principal.post {
                if (pantalla.isFinishing || pantalla.isDestroyed) return@post
                resultado.onSuccess(bien).onFailure { falla(comoError(it)) }
            }
        }
    }

    private fun comoError(e: Throwable) = when (e) {
        is ApiError -> e
        is IOException -> ApiError(pantalla.getString(R.string.error_red), 0)
        else -> ApiError(pantalla.getString(R.string.error_servidor), 0)
    }

    private fun enviar(direccion: String, token: String?, cuerpo: JSONObject?): JSONObject {
        val conexion = URL(direccion).openConnection() as HttpURLConnection
        try {
            conexion.connectTimeout = 6000
            conexion.readTimeout = 8000
            conexion.instanceFollowRedirects = false // la sesión no viaja a otra dirección
            conexion.setRequestProperty("Accept", "application/json")
            if (token != null) conexion.setRequestProperty("Authorization", "Bearer $token")
            if (cuerpo != null) {
                conexion.requestMethod = "POST"
                conexion.doOutput = true
                conexion.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                conexion.outputStream.use { it.write(cuerpo.toString().toByteArray()) }
            }
            val estado = conexion.responseCode
            val entrada = if (estado in 200..299) conexion.inputStream else conexion.errorStream
            val texto = entrada?.use { it.readBytes().toString(Charsets.UTF_8) }.orEmpty()
            val json = try {
                JSONObject(texto)
            } catch (e: JSONException) {
                throw ApiError(pantalla.getString(R.string.error_servidor), estado)
            }
            if (estado !in 200..299) throw ApiError(json.optString("error"), estado)
            return json
        } finally {
            conexion.disconnect()
        }
    }

    private companion object {
        val hilo = Executors.newSingleThreadExecutor()
        val principal = Handler(Looper.getMainLooper())
    }
}
