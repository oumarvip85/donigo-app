import java.util.Properties

// Signature de publication : android/key.properties (créé par l'intégration continue depuis les secrets, jamais versionné).
val keystoreProperties = Properties().apply {
    val f = rootProject.file("key.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

android {
    namespace = "ci.donigo.donigo_livreur"
    // flutter_local_notifications 23 / androidx.core 1.19 exigent la compilation contre l'API 37
    compileSdk = maxOf(flutter.compileSdkVersion, 37)
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
        // requis par flutter_local_notifications (notifications d'appel)
        isCoreLibraryDesugaringEnabled = true
    }

    defaultConfig {
        applicationId = "ci.donigo.livreur"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        // Uses the version code from pubspec.yaml. When using split APKs, 1000 * ABI_VERSION
        // is added automatically by Flutter. (https://developer.android.com/studio/build/configure-apk-splits#configure-APK-versions)
        // You can force using the value of versionCode by specifying the `-P force-version-code-ignoring-abi=true`
        // flag during build.
        versionCode = flutter.versionCode
        versionName = flutter.versionName
        // clé Android Google (Navigation SDK + Maps SDK), fournie par le secret CI MAPS_ANDROID_KEY ; jamais dans Git
        manifestPlaceholders["mapsApiKey"] = System.getenv("MAPS_ANDROID_KEY") ?: ""
    }

    signingConfigs {
        create("release") {
            if (keystoreProperties.isNotEmpty()) {
                storeFile = file(keystoreProperties["storeFile"] as String)
                storePassword = keystoreProperties["storePassword"] as String
                keyAlias = keystoreProperties["keyAlias"] as String
                keyPassword = keystoreProperties["keyPassword"] as String
            }
        }
    }

    buildTypes {
        release {
            // clé de publication si fournie, sinon clé de débogage (APK de test uniquement, refusé par Google Play)
            signingConfig = if (keystoreProperties.isNotEmpty()) signingConfigs.getByName("release") else signingConfigs.getByName("debug")
            // règles de conservation du Navigation SDK (évite un arrêt à l'ouverture de la navigation si R8 retire une classe)
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}

dependencies {
    // version « nio » exigée par le Navigation SDK 8.x (google_navigation_flutter)
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs_nio:2.1.5")
    // service natif de présence (position en arrière-plan)
    implementation("com.google.android.gms:play-services-location:21.3.0")
}
