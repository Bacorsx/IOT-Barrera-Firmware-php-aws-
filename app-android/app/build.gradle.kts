plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.android)
}

// La app usa solo Android y Kotlin, sin bibliotecas externas.
android {
    namespace = "cl.tranquera.app"
    compileSdk = 36

    defaultConfig {
        applicationId = "cl.tranquera.app"
        minSdk = 26
        targetSdk = 36
        versionCode = 2
        versionName = "2.0"
    }

    buildTypes {
        debug {
            // Permite probar contra un servidor de la red local sin certificado.
            manifestPlaceholders["textoPlano"] = "true"
        }
        release {
            // Publicada, la app solo acepta HTTPS.
            manifestPlaceholders["textoPlano"] = "false"
            isMinifyEnabled = false
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_11
        targetCompatibility = JavaVersion.VERSION_11
    }
    kotlinOptions {
        jvmTarget = "11"
    }
}
