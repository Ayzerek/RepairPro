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
    @get:Input abstract val alternateSite: Property<String>
    @get:Input abstract val caDer: Property<String>
    @get:OutputDirectory abstract val resDir: DirectoryProperty

    @TaskAction fun generate() {
        val output = resDir.get().asFile
        val site = siteUrl.get().trim()
        val alternate = alternateSite.get().trim()
        val addresses = listOf(site, alternate).filter { it.isNotEmpty() }.map { URI(it) }.distinct()
        require(addresses.all { it.scheme == "https" && it.host != null &&
                it.userInfo == null && it.rawQuery == null && it.fragment == null }) {
            "Site entries must be HTTPS URLs without credentials, query or fragment."
        }
        val caFile = output.resolve("raw/repairpro_site_ca.der")
        val hosts = addresses.map { it.host }.distinct()
        val localTrust = if (hosts.isNotEmpty() && caDer.get().isNotEmpty()) {
            caFile.parentFile.mkdirs()
            caFile.writeBytes(Base64.getDecoder().decode(caDer.get()))
            val domains = hosts.joinToString("") { """<domain includeSubdomains="false">$it</domain>""" }
            """<domain-config cleartextTrafficPermitted="false">$domains
                <trust-anchors><certificates src="system"/><certificates src="@raw/repairpro_site_ca"/></trust-anchors></domain-config>"""
        } else {
            caFile.delete()
            ""
        }
        val emulator = if (localTrust.isNotEmpty() && "10.0.2.2" in hosts) "" else
            """<domain-config cleartextTrafficPermitted="true"><domain>10.0.2.2</domain></domain-config>"""
        output.resolve("xml/repairpro_site_security.xml").apply {
            parentFile.mkdirs()
            writeText("""<network-security-config><base-config cleartextTrafficPermitted="false"/>
                $localTrust $emulator</network-security-config>""")
        }
        output.resolve("values/repairpro_site.xml").apply {
            parentFile.mkdirs()
            fun escaped(value: String) = value.replace("&","&amp;").replace("'","\\'")
            writeText("""<resources><string name="repairpro_site" translatable="false">${escaped(site)}</string>
                <string name="repairpro_site_alternate" translatable="false">${escaped(alternate)}</string></resources>""")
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
        alternateSite.set(defines["REPAIRPRO_SITE_ALTERNATE"].orEmpty())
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
