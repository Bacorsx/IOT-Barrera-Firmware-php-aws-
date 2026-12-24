package cl.tranquera.app

import java.time.LocalDate
import java.time.LocalDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter

/** El condominio usa la hora de Chile, aunque el teléfono esté en otra zona. */
object Fechas {
    private val servidor = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
    private val envio = DateTimeFormatter.ofPattern("yyyy-MM-dd'T'HH:mm")
    private val visible = DateTimeFormatter.ofPattern("dd-MM HH:mm")
    private val dia = DateTimeFormatter.ofPattern("dd-MM-yyyy")

    fun ahora(): LocalDateTime = LocalDateTime.now(ZoneId.of("America/Santiago")).withSecond(0).withNano(0)
    fun paraEnviar(momento: LocalDateTime): String = momento.format(envio)
    fun mostrar(momento: LocalDateTime): String = momento.format(visible)
    fun mostrar(texto: String): String = mostrar(LocalDateTime.parse(texto, servidor))
    fun mostrarDia(texto: String): String = LocalDate.parse(texto).format(dia)
}
