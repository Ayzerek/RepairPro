package kz.repairpro.repairpro_mobile

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.webkit.*
import android.widget.Toast
import java.net.URL
import javax.net.ssl.HttpsURLConnection

/** Handles the user's camera, location, file and save choices for the configured site. */
class SiteDevice(
    private val activity: Activity, private val web: WebView,
    private val trusted: (String?) -> Boolean
) : WebChromeClient() {
    private var camera: PermissionRequest? = null
    private var geo: GeolocationPermissions.Callback? = null
    private var geoSite: String? = null
    private var file: ValueCallback<Array<Uri>>? = null
    private var download: String? = null

    private fun permitted(name: String) = activity.checkSelfPermission(name) == PackageManager.PERMISSION_GRANTED
    private fun sameOrigin(origin: String?): Boolean {
        if (!trusted(origin) || !trusted(web.url)) return false
        val current = Uri.parse(web.url)
        val requested = Uri.parse(origin)
        return current.scheme == requested.scheme && current.encodedAuthority.equals(requested.encodedAuthority, true)
    }
    override fun onPermissionRequest(request: PermissionRequest) {
        if (!sameOrigin(request.origin.toString()) ||
            PermissionRequest.RESOURCE_VIDEO_CAPTURE !in request.resources || camera != null) {
            request.deny()
            return
        }
        camera = request
        if (permitted(Manifest.permission.CAMERA)) permissionsResult(CAMERA)
        else activity.requestPermissions(arrayOf(Manifest.permission.CAMERA), CAMERA)
    }
    override fun onPermissionRequestCanceled(request: PermissionRequest) { if (camera === request) camera = null }
    override fun onGeolocationPermissionsShowPrompt(origin: String, callback: GeolocationPermissions.Callback) {
        if (!sameOrigin(origin) || geo != null) {
            callback.invoke(origin,false,false)
            return
        }
        geoSite = origin; geo = callback
        if (permitted(Manifest.permission.ACCESS_COARSE_LOCATION)) permissionsResult(LOCATION)
        else activity.requestPermissions(arrayOf(Manifest.permission.ACCESS_COARSE_LOCATION, Manifest.permission.ACCESS_FINE_LOCATION), LOCATION)
    }
    override fun onGeolocationPermissionsHidePrompt() { geo = null; geoSite = null }
    fun permissionsResult(request: Int) {
        if (request == CAMERA) {
            camera?.let {
                if (sameOrigin(it.origin.toString()) && permitted(Manifest.permission.CAMERA))
                    it.grant(arrayOf(PermissionRequest.RESOURCE_VIDEO_CAPTURE))
                else it.deny()
            }
            camera = null
        }
        if (request == LOCATION) {
            geo?.invoke(geoSite, sameOrigin(geoSite) && permitted(Manifest.permission.ACCESS_COARSE_LOCATION),false)
            geo = null; geoSite = null
        }
    }

    override fun onShowFileChooser(view: WebView, callback: ValueCallback<Array<Uri>>, params: FileChooserParams): Boolean {
        file?.onReceiveValue(null); file = null
        if (!trusted(view.url)) { callback.onReceiveValue(null); return true }
        file = callback
        val accepted = params.acceptTypes.flatMap { it.split(',') }.map { it.trim() }.filter { it.contains('/') }
        val intent = Intent(Intent.ACTION_OPEN_DOCUMENT).addCategory(Intent.CATEGORY_OPENABLE).apply {
            type = accepted.singleOrNull() ?: "*/*"
            if (accepted.size > 1) putExtra(Intent.EXTRA_MIME_TYPES, accepted.toTypedArray())
            putExtra(Intent.EXTRA_ALLOW_MULTIPLE, params.mode == FileChooserParams.MODE_OPEN_MULTIPLE)
        }
        try { activity.startActivityForResult(intent, PICK) }
        catch (_: android.content.ActivityNotFoundException) { file = null; callback.onReceiveValue(null) }
        return true
    }

    fun saveAs(url: String, disposition: String?, mime: String?) {
        if (!trusted(url) || !trusted(web.url) || download != null) return
        download = url
        val intent = Intent(Intent.ACTION_CREATE_DOCUMENT).addCategory(Intent.CATEGORY_OPENABLE).apply {
            type = mime?.substringBefore(';')?.takeIf { it.contains('/') } ?: "application/octet-stream"
            putExtra(Intent.EXTRA_TITLE, URLUtil.guessFileName(url,disposition,mime).substringAfterLast('/'))
        }
        try { activity.startActivityForResult(intent,SAVE) }
        catch (_: android.content.ActivityNotFoundException) { download = null; message("Сақтайтын қолданба табылмады.") }
    }
    fun result(request: Int, result: Int, data: Intent?) {
        if (request == PICK) {
            val files = if (result == Activity.RESULT_OK && data != null) {
                val clip = data.clipData
                (if (clip != null) List(clip.itemCount) { clip.getItemAt(it).uri } else listOfNotNull(data.data))
                    .filter { it.scheme == "content" }.toTypedArray().takeIf { it.isNotEmpty() }
            } else null
            file?.onReceiveValue(files); file = null
        }
        if (request == SAVE) {
            val url = download
            download = null
            val target = data?.data
            if (result == Activity.RESULT_OK && url != null && target?.scheme == "content") {
                val cookies = CookieManager.getInstance().getCookie(url)
                Thread {
                    try { copyDocument(url, cookies, target); message("Файл сақталды.") }
                    catch (_: Exception) { message("Файл сақталмады. Қосылымды тексеріңіз.") }
                }.start()
            }
        }
    }
    private fun copyDocument(url: String, cookies: String?, target: Uri) {
        val connection = URL(url).openConnection() as HttpsURLConnection
        connection.instanceFollowRedirects = false
        connection.connectTimeout = 15000; connection.readTimeout = 30000
        if (!cookies.isNullOrEmpty()) connection.setRequestProperty("Cookie",cookies)
        try {
            check(connection.responseCode in 200..299)
            connection.inputStream.use { input ->
                requireNotNull(activity.contentResolver.openOutputStream(target,"wt")).use { output -> input.copyTo(output) }
            }
        } finally { connection.disconnect() }
    }
    private fun message(value: String) = activity.runOnUiThread { Toast.makeText(activity,value,Toast.LENGTH_SHORT).show() }
    fun close() {
        camera?.deny(); geo?.invoke(geoSite,false,false); file?.onReceiveValue(null)
        camera = null; geo = null; file = null
    }
    private companion object {
        const val CAMERA = 41
        const val LOCATION = 42
        const val PICK = 43
        const val SAVE = 44
    }
}
