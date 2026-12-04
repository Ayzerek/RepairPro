package kz.repairpro.repairpro_mobile

import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.graphics.Color
import android.net.ConnectivityManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.print.PrintAttributes
import android.print.PrintManager
import android.view.Gravity
import android.view.View
import android.webkit.CookieManager
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.*
import java.net.URI
import java.net.InetAddress

class SiteActivity : Activity() {
    private lateinit var web: WebView
    private lateinit var device: SiteDevice
    private lateinit var notice: LinearLayout
    private lateinit var problem: TextView
    private lateinit var progress: ProgressBar
    private lateinit var home: String
    private var openingEntry: String? = null
    private val knownSites by lazy {
        listOf(getString(R.string.repairpro_site), getString(R.string.repairpro_site_alternate))
            .filter { validated(it) != null }.distinct()
    }
    private val options by lazy { getSharedPreferences("repairpro.site", MODE_PRIVATE) }
    private val pine = Color.rgb(16, 46, 41)
    private fun dp(value: Int) = (resources.displayMetrics.density * value).toInt()

    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        val saved = options.getString("entry", null)
        home = if (saved != null && saved !in knownSites) saved else currentNetworkEntry()
        state?.getString("activeSite")?.takeIf { it in knownSites || it == saved }?.let { home = it }
        val root = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(pine) }
        root.setOnApplyWindowInsetsListener { view, insets ->
            view.setPadding(insets.systemWindowInsetLeft, insets.systemWindowInsetTop,
                insets.systemWindowInsetRight, insets.systemWindowInsetBottom)
            insets
        }
        val bar = LinearLayout(this).apply { gravity = Gravity.CENTER_VERTICAL; setPadding(dp(14), 0, dp(3), 0) }
        bar.addView(TextView(this).apply {
            text = "RepairPro"; textSize = 17f; setTextColor(Color.WHITE)
            setTypeface(typeface, android.graphics.Typeface.BOLD)
        }, LinearLayout.LayoutParams(0, -2, 1f))
        bar.addView(TextView(this).apply {
            text = "⋮"; textSize = 27f; gravity = Gravity.CENTER; setTextColor(Color.WHITE)
            contentDescription = "Қолданба мәзірі"; isFocusable = true
            setOnClickListener { menu(it) }
        }, dp(48), dp(48))
        root.addView(bar)
        progress = ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal)
        root.addView(progress, -1, dp(2))
        web = WebView(this)
        device = SiteDevice(this, web, ::trustedOrigin)
        notice = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER
            setPadding(dp(28),dp(16),dp(28),dp(16)); setBackgroundColor(Color.rgb(245,244,236))
        }
        problem = TextView(this).apply { textSize = 18f; gravity = Gravity.CENTER; setTextColor(pine) }
        notice.addView(problem)
        listOf("Қайта ашу" to { openHome() }, "Сайт мекенжайы" to { chooseAddress() },
            "Клиент қолданбасы" to { nativeClient() }).forEach { (label, action) ->
            notice.addView(Button(this).apply { text = label; setOnClickListener { action() } })
        }
        root.addView(notice, LinearLayout.LayoutParams(-1,0,1f))
        root.addView(web, LinearLayout.LayoutParams(-1,0,1f))
        setContentView(root)
        web.settings.apply {
            javaScriptEnabled = true; domStorageEnabled = true; useWideViewPort = true
            loadWithOverviewMode = true; allowFileAccess = false; allowContentAccess = false
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            setGeolocationEnabled(true)
        }
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, false)
        web.webChromeClient = device
        web.setDownloadListener { url, _, disposition, mime, _ -> device.saveAs(url, disposition, mime) }
        web.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
                if (!request.isForMainFrame) return false
                val uri = request.url
                if (uri.toString() == "repairpro-print://document") {
                    if (trustedOrigin(web.url)) printPage()
                    return true
                }
                if (trustedOrigin(uri.toString())) return false
                if (uri.scheme in listOf("https", "tel", "mailto") && request.hasGesture()) external(uri)
                return true
            }
            override fun onPageStarted(view: WebView, url: String, favicon: android.graphics.Bitmap?) {
                progress.visibility = View.VISIBLE
            }
            override fun onPageFinished(view: WebView, url: String) {
                if (url == openingEntry) openingEntry = null
                progress.visibility = View.INVISIBLE
                if (trustedOrigin(url)) {
                    view.evaluateJavascript("window.print=function(){location.href='repairpro-print://document'}", null)
                }
            }
            override fun onReceivedError(view: WebView, request: WebResourceRequest, error: WebResourceError) {
                if (request.isForMainFrame && request.method == "GET" && request.url.toString() == openingEntry &&
                    error.errorCode in setOf(ERROR_CONNECT, ERROR_TIMEOUT, ERROR_HOST_LOOKUP)) {
                    openingEntry = null
                    val alternate = knownSites.firstOrNull { it != home }
                    if (alternate != null) {
                        home = alternate
                        web.loadUrl(alternate)
                        return
                    }
                }
                if (request.isForMainFrame) failed("Сайтқа қосылу мүмкін болмады. Ноутбук пен телефон бір Wi-Fi желісінде екенін және сервис қосулы екенін тексеріңіз.")
            }
            override fun onReceivedSslError(view: WebView, handler: android.webkit.SslErrorHandler,
                                            error: android.net.http.SslError) {
                handler.cancel()
                if (error.url == view.url || error.url == home) {
                    failed("Сайт сертификаты расталмады. Ноутбуктің мекенжайын және қолданбаның нұсқасын тексеріңіз.")
                }
            }
        }
        if (state?.getBundle("web")?.let { web.restoreState(it) } == null) openHome() else displayWeb()
        if (Build.VERSION.SDK_INT >= 33) {
            onBackInvokedDispatcher.registerOnBackInvokedCallback(
                android.window.OnBackInvokedDispatcher.PRIORITY_DEFAULT) { goBack() }
        }
    }

    private fun validated(value: String): URI? = runCatching { URI(value) }.getOrNull()?.takeIf {
        it.scheme.equals("https", true) && it.host != null && it.rawUserInfo == null
    }
    private fun currentNetworkEntry(): String {
        val primary = knownSites.firstOrNull() ?: return ""
        if (knownSites.size == 1) return primary
        val connectivity = getSystemService(ConnectivityManager::class.java)
        val routes = connectivity.getLinkProperties(connectivity.activeNetwork)?.routes.orEmpty()
        return knownSites.firstOrNull { entry ->
            val host = URI(entry).host
            host.matches(Regex("""\d{1,3}(\.\d{1,3}){3}""")) && runCatching {
                val ip = InetAddress.getByName(host)
                routes.any { !it.isDefaultRoute && it.matches(ip) }
            }.getOrDefault(false)
        } ?: primary
    }

    private fun trustedOrigin(value: String?): Boolean {
        val target = validated(value ?: return false) ?: return false
        val site = validated(home) ?: return false
        fun port(uri: URI) = if (uri.port < 0) 443 else uri.port
        return site.host.equals(target.host, true) && (port(site) == port(target) ||
            (port(site) == 8445 && port(target) == 8444))
    }

    private fun displayWeb() {
        notice.visibility = View.GONE; web.visibility = View.VISIBLE
    }
    private fun openHome() {
        if (validated(home) == null) {
            failed("RepairPro сайтының HTTPS мекенжайын енгізіңіз.")
            return
        }
        openingEntry = home.takeIf { it in knownSites && knownSites.size > 1 }
        displayWeb(); web.loadUrl(home)
    }
    private fun failed(message: String) {
        problem.text = message; web.visibility = View.GONE
        notice.visibility = View.VISIBLE; progress.visibility = View.INVISIBLE
    }
    private fun nativeClient() = startActivity(Intent(this, MainActivity::class.java))
    private fun external(uri: Uri) {
        try { startActivity(Intent(Intent.ACTION_VIEW, uri)) }
        catch (_: android.content.ActivityNotFoundException) { Toast.makeText(this,"Ашатын қолданба табылмады.",Toast.LENGTH_SHORT).show() }
    }
    private fun printPage() {
        if (web.visibility != View.VISIBLE || !trustedOrigin(web.url)) return
        val name = web.title?.take(100) ?: "RepairPro"
        (getSystemService(PRINT_SERVICE) as PrintManager).print(name, web.createPrintDocumentAdapter(name),
            PrintAttributes.Builder().setMediaSize(PrintAttributes.MediaSize.ISO_A4).build())
    }
    private fun menu(anchor: View) {
        val popup = PopupMenu(this,anchor)
        fun entry(label: String, action: () -> Unit) {
            popup.menu.add(label).setOnMenuItemClickListener { action(); true }
        }
        entry("Сайттың басы") { openHome() }
        entry("Басып шығару / PDF") { printPage() }
        entry("Браузерде ашу") { if (validated(home) != null) external(Uri.parse(home)) else chooseAddress() }
        entry("Сайт мекенжайы") { chooseAddress() }
        entry("Клиент қолданбасы") { nativeClient() }
        popup.show()
    }
    private fun chooseAddress() {
        val input = EditText(this).apply {
            setSingleLine(); inputType = android.text.InputType.TYPE_CLASS_TEXT or android.text.InputType.TYPE_TEXT_VARIATION_URI
            setText(home); hint = "https://…/RepairPro/login2.php"
        }
        val dialog = AlertDialog.Builder(this).setTitle("Сайт мекенжайы").setView(input)
            .setPositiveButton("Сақтау", null).setNegativeButton("Бас тарту", null).create()
        dialog.show()
        dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener {
            val value = input.text.toString().trim()
            val uri = validated(value)
            if (uri == null || uri.rawQuery != null || uri.rawFragment != null) {
                input.error = "Кіру бетінің толық HTTPS мекенжайын енгізіңіз."
            } else {
                home = value; options.edit().putString("entry", home).apply(); dialog.dismiss()
                web.clearHistory(); openHome()
            }
        }
    }
    private fun goBack() { if (web.visibility == View.VISIBLE && web.canGoBack()) web.goBack() else finish() }
    @Deprecated("Older Android back dispatch") override fun onBackPressed() = goBack()
    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putString("activeSite", home)
        if (web.visibility == View.VISIBLE) outState.putBundle("web", Bundle().apply { web.saveState(this) })
    }
    override fun onPause() { CookieManager.getInstance().flush(); web.onPause(); super.onPause() }
    override fun onResume() { super.onResume(); web.onResume() }
    override fun onActivityResult(request: Int, result: Int, data: Intent?) {
        super.onActivityResult(request,result,data); device.result(request,result,data)
    }
    override fun onRequestPermissionsResult(request: Int, names: Array<out String>, results: IntArray) {
        super.onRequestPermissionsResult(request,names,results); device.permissionsResult(request)
    }
    override fun onDestroy() { device.close(); web.destroy(); super.onDestroy() }
}
