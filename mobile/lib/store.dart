import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';

import 'request.dart';
import 'connection.dart';
import 'http_client.dart' if (dart.library.io) 'http_client_io.dart';

final class StoreError implements Exception {
  const StoreError(this.message);
  final String message;
  @override
  String toString() => message;
}

class RepairStore extends ChangeNotifier {
  RepairStore({SharedPreferencesAsync? preferences, http.Client? client})
      : _prefs = preferences ?? SharedPreferencesAsync(),
        _client = client ?? createClient();
  final SharedPreferencesAsync _prefs;
  final http.Client _client;
  static const storageKey = 'repairpro.demo.v1';
  static const _addressKey = 'repairpro.server.address';
  String preferredAddress = defaultApi;
  List<RepairRequest> _demo = [], _live = [];
  int _lastId = 103;
  Uri? _endpoint;
  String _cookie = '';
  String? clientName;
  bool _busy = false;
  bool get busy => _busy;
  bool get online => _endpoint != null;
  List<RepairRequest> get requests => List.unmodifiable(online ? _live : _demo);

  Future<void> load() async {
    final savedAddress = await _prefs.getString(_addressKey);
    if (savedAddress != null && serverAddress(savedAddress) != null) {
      preferredAddress = savedAddress;
    }
    final raw = await _prefs.getString(storageKey);
    if (raw == null) {
      final seeds = demoRequests(DateTime.now());
      await _persist(seeds, _lastId);
    } else {
      final doc = jsonDecode(raw) as Map<String, dynamic>;
      _demo = _decode(doc['requests']);
      _lastId = doc['last_id'] as int;
    }
    notifyListeners();
  }

  static List<RepairRequest> _decode(Object? json) => (json as List)
      .map((v) => RepairRequest.fromJson(v as Map<String, dynamic>))
      .toList();
  Future<void> _persist(List<RepairRequest> next, int last) async {
    await _prefs.setString(
      storageKey,
      jsonEncode({
        'last_id': last,
        'requests': next.map((e) => e.toJson()).toList(),
      }),
    );
    _demo = next;
    _lastId = last;
  }

  Future<void> _during(Future<void> Function() action) async {
    if (busy) throw const StoreError('Алдыңғы әрекеттің аяқталуын күтіңіз.');
    _busy = true;
    notifyListeners();
    try {
      await action();
    } finally {
      _busy = false;
      notifyListeners();
    }
  }

  Future<Map<String, dynamic>> _call(
    Uri uri,
    String action,
    Map<String, dynamic> fields,
  ) async {
    final request = http.Request('POST', uri)
      ..followRedirects = false
      ..headers['Content-Type'] = 'application/json'
      ..bodyBytes = utf8.encode(jsonEncode({'action': action, ...fields}));
    if (!kIsWeb && _cookie.isNotEmpty && uri == _endpoint)
      request.headers['Cookie'] = _cookie;
    try {
      final response = await _client
          .send(request)
          .then(http.Response.fromStream)
          .timeout(const Duration(seconds: 12));
      final data =
          jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
      if (response.statusCode < 200 ||
          response.statusCode >= 300 ||
          data['ok'] != true) {
        if (response.statusCode == 401 && action != 'login') _forgetSession();
        throw StoreError(data['error'] as String? ?? 'Сұрау орындалмады.');
      }
      if (!kIsWeb && action == 'login') {
        // Apache can send the initial and regenerated session IDs in order.
        // package:http combines those Set-Cookie fields into a single string.
        final sessionCookies = RegExp(r'(?:^|,)\s*(PHPSESSID=[^;,\s]+)')
            .allMatches(response.headers['set-cookie'] ?? '');
        if (sessionCookies.isEmpty)
          throw const StoreError('Сервер сессияны ашпады.');
        _cookie = sessionCookies.last.group(1)!;
      }
      return data;
    } on StoreError {
      rethrow;
    } catch (_) {
      throw const StoreError(
        'Серверге қосыла алмадық. Байланысты тексеріп, өтінімдер тізімін жаңартыңыз.',
      );
    }
  }

  static Uri? serverAddress(String input) {
    final url = Uri.tryParse(expandLaptopAddress(input));
    if (url == null ||
        url.host.isEmpty ||
        url.userInfo.isNotEmpty ||
        url.hasQuery ||
        url.hasFragment) return null;
    final local = [
      'localhost',
      '127.0.0.1',
      '10.0.2.2',
      '::1',
    ].contains(url.host);
    if (url.scheme != 'https' && !(url.scheme == 'http' && local)) return null;
    return url;
  }

  void _accept(Map<String, dynamic> response) {
    final next = _decode(response['requests']);
    clientName = response['name'] as String;
    _live = next;
  }

  Future<void> login(String address, String email, String password) =>
      _during(() async {
        final url = serverAddress(address);
        if (url == null) throw const StoreError('HTTPS мекенжайын енгізіңіз.');
        final data = await _call(url, 'login', {
          'email': email.trim(),
          'password': password,
        });
        _accept(data);
        _endpoint = url;
        preferredAddress = url.toString();
        // Server access succeeds even if the optional address preference fails.
        try {
          await _prefs.setString(_addressKey, preferredAddress);
        } catch (_) {}
      });
  void _forgetSession() {
    _endpoint = null;
    _cookie = '';
    _live = [];
    clientName = null;
  }

  Future<void> logout() => _during(() async {
        try {
          if (online) await _call(_endpoint!, 'logout', {});
        } finally {
          _forgetSession();
        }
      });
  Future<void> refresh() => _during(() async {
        if (online) _accept(await _call(_endpoint!, 'list', {}));
      });
  RepairRequest _editable(int id) {
    final item = requests.where((r) => r.id == id).firstOrNull;
    if (item == null || !item.editable)
      throw const StoreError('Тек жаңа өтінімді өзгертуге болады.');
    return item;
  }

  Future<void> save(String device, String problem, DateTime? date, {int? id}) =>
      _during(() async {
        final existing = id == null ? null : _editable(id);
        final error = validateDevice(device) ??
            validateProblem(problem) ??
            validateDate(
              date,
              original: existing?.bringDate,
              editing: existing != null,
            );
        if (error != null) throw StoreError(error);
        if (online) {
          _accept(
            await _call(_endpoint!, id == null ? 'create' : 'update', {
              'device': device.trim(),
              'problem': problem.trim(),
              'bring_date': date == null ? null : isoDay(date),
              if (id != null) 'id': id,
            }),
          );
        } else {
          final newId = id ?? _lastId + 1;
          final next = RepairRequest(
            id: newId,
            device: device.trim(),
            problem: problem.trim(),
            created: existing?.created ?? DateTime.now(),
            status: 'Жаңа',
            price: existing?.price ?? 0,
            bringDate: date,
          );
          await _persist([
            ..._demo.where((r) => r.id != newId),
            next,
          ], id == null ? newId : _lastId);
        }
      });
  Future<void> remove(int id) => _during(() async {
        _editable(id);
        if (online) {
          _accept(await _call(_endpoint!, 'delete', {'id': id}));
        } else {
          await _persist(_demo.where((r) => r.id != id).toList(), _lastId);
        }
      });
  @override
  void dispose() {
    _client.close();
    super.dispose();
  }
}
