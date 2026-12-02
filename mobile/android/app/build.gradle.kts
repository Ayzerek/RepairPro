import java.net.URI
import java.util.Base64
import org.gradle.api.tasks.Input
import org.gradle.api.tasks.OutputDirectory

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

abstract class SiteResources : DefaultTask() {
    @get:Input abstract val siteUrl: Property<String>
    @get:Input abstract val caDer: Property<String>
    @get:OutputDirectory abstract val resDir: DirectoryProperty

    @TaskAction fun generate() {
        val output = resDir.get().asFile
        val site = siteUrl.get().trim()
        val address = if (site.isEmpty()) null else URI(site)
        require(address == null || (address.scheme == "https" && address.host != null &&
                address.userInfo == null && address.rawQuery == null && address.fragment == null)) {
            "REPAIRPRO_SITE must be a full HTTPS site entry URL without credentials, query or fragment."
        }
        val caFile = output.resolve("raw/repairpro_site_ca.der")
        val localTrust = if (address != null && caDer.get().isNotEmpty()) {
            caFile.parentFile.mkdirs()
            caFile.writeBytes(Base64.getDecoder().decode(caDer.get()))
            """<domain-config cleartextTrafficPermitted="false"><domain includeSubdomains="false">${address.host}</domain>
                <trust-anchors><certificates src="system"/><certificates src="@raw/repairpro_site_ca"/></trust-anchors></domain-config>"""
        } else {
            caFile.delete()
            ""
        }
        val emulator = if (localTrust.isNotEmpty() && address?.host == "10.0.2.2") "" else
            """<domain-config cleartextTrafficPermitted="true"><domain>10.0.2.2</domain></domain-config>"""
        output.resolve("xml/repairpro_site_security.xml").apply {
            parentFile.mkdirs()
            writeText("""<network-security-config><base-config cleartextTrafficPermitted="false"/>
                $localTrust $emulator</network-security-config>""")
        }
        output.resolve("values/repairpro_site.xml").apply {
            parentFile.mkdirs()
            writeText("""<resources><string name="repairpro_site" translatable="false">${site.replace("&","&amp;").replace("'","\\'")}</string></resources>""")
        }
    }
}

val defines = providers.gradleProperty("dart-defines").orElse("").get()
    .split(',').filter { it.isNotEmpty() }.map {
        String(Base64.getDecoder().decode(it), Charsets.UTF_8)
    }.associate { it.substringBefore('=') to it.substringAfter('=', "") }
androidComponents.onVariants { variant ->
    val variantName = variant.name.replaceFirstChar { it.uppercase() }
    val siteResources = tasks.register<SiteResources>("generate${variantName}RepairProSiteResources") {
        siteUrl.set(defines["REPAIRPRO_SITE"].orEmpty())
        caDer.set(defines["REPAIRPRO_CA_DER"].orEmpty())
    }
    variant.sources.res?.addGeneratedSourceDirectory(siteResources, SiteResources::resDir)
}

android {
    namespace = "kz.repairpro.repairpro_mobile"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "kz.repairpro.repairpro_mobile"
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
    }

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("debug")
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
