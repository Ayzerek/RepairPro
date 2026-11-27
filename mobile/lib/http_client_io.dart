import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:http/io_client.dart';

import 'connection.dart';

http.Client createClient() {
  if (defaultApi.isEmpty || localCaDer.isEmpty) return http.Client();
  final lines = RegExp(r'.{1,64}').allMatches(localCaDer).map((m) => m[0]).join('\n');
  final ca = Platform.isIOS ? base64Decode(localCaDer) :
      ascii.encode('-----BEGIN CERTIFICATE-----\n$lines\n-----END CERTIFICATE-----\n');
  return _ApiClient(Uri.parse(defaultApi), ca);
}

class _ApiClient extends http.BaseClient {
  _ApiClient(this.api, List<int> ca)
      : local = IOClient(HttpClient(
            context: SecurityContext()
              ..setTrustedCertificatesBytes(ca)));

  final Uri api;
  final IOClient local;
  final http.Client standard = http.Client();

  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) {
    final url = request.url;
    final address = InternetAddress.tryParse(url.host);
    final bytes = address?.rawAddress;
    final lanIp = bytes != null &&
        bytes.length == 4 &&
        (bytes[0] == 10 ||
            (bytes[0] == 192 && bytes[1] == 168) ||
            (bytes[0] == 172 && bytes[1] >= 16 && bytes[1] <= 31));
    final laptopApi = url.scheme == 'https' &&
        url.port == api.port &&
        url.path == api.path &&
        (url.host == api.host || lanIp);
    return (laptopApi ? local : standard).send(request);
  }

  @override
  void close() {
    local.close();
    standard.close();
  }
}
