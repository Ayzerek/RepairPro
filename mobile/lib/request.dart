enum RequestSort { newest, device }

enum RepairStage {
  order('Тапсырыс'),
  arrival('Алып келу'),
  diagnosis('Диагностика'),
  repair('Жөндеу'),
  ready('Дайын');

  const RepairStage(this.title);
  final String title;
}

// These six literal values can be written by the original client2/master2 pages.
const _webStatusAliases = {
  'Р–Р°ТЈР°': 'Жаңа',
  'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ': 'Алып келуді күтуде',
  'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹': 'Диагностика жасалды',
  'Р–У©РЅРґРµР»СѓРґРµ': 'Жөнделуде',
  'РћСЂС‹РЅРґР°Р»СѓРґР°': 'Орындалуда',
  'Р”Р°Р№С‹РЅ': 'Дайын',
};

String isoDay(DateTime date) => date.toIso8601String().substring(0, 10);
DateTime dayOf(DateTime d) => DateTime(d.year, d.month, d.day);
const months = [
  'қаңтар',
  'ақпан',
  'наурыз',
  'сәуір',
  'мамыр',
  'маусым',
  'шілде',
  'тамыз',
  'қыркүйек',
  'қазан',
  'қараша',
  'желтоқсан',
];
String displayDate(DateTime d) => '${d.day} ${months[d.month - 1]} ${d.year}';

class RepairRequest {
  const RepairRequest({
    required this.id,
    required this.device,
    required this.problem,
    required this.status,
    required this.created,
    this.bringDate,
    this.price = 0,
  });
  final int id;
  final String device, problem, status;
  final DateTime created;
  final DateTime? bringDate;
  final double price;
  String get displayStatus => _webStatusAliases[status] ?? status;
  // The API only allows mutations when the stored value exactly matches «Жаңа».
  bool get editable => status == 'Жаңа';
  bool get complete =>
      displayStatus == 'Дайын' || displayStatus == 'Клиентке берілді';
  bool get cancelled =>
      const {'Бас тартылды', 'Күші жойылды', 'Жойылды'}.contains(displayStatus);
  RepairStage? get stage => switch (displayStatus) {
        'Жаңа' => RepairStage.order,
        'Алып келуді күтуде' => RepairStage.arrival,
        'Диагностика' || 'Диагностика жасалды' => RepairStage.diagnosis,
        'Жөнделуде' || 'Орындалуда' || 'Тексерілуде' => RepairStage.repair,
        'Дайын' || 'Клиентке берілді' => RepairStage.ready,
        _ => null,
      };
  String get number => 'RP-${id.toString().padLeft(4, '0')}';

  factory RepairRequest.fromJson(Map<String, dynamic> json) => RepairRequest(
        id: json['id'] as int,
        device: json['device'] as String,
        problem: json['problem'] as String,
        status: json['status'] as String,
        created: DateTime.parse(json['created_at'] as String),
        bringDate: DateTime.tryParse(json['bring_date'] as String? ?? ''),
        price: (json['agreed_price'] as num).toDouble(),
      );
  Map<String, dynamic> toJson() => {
        'id': id,
        'device': device,
        'problem': problem,
        'status': status,
        'created_at': created.toIso8601String(),
        'bring_date': bringDate == null ? null : isoDay(bringDate!),
        'agreed_price': price,
      };
}

String? validateDevice(String? input) {
  final n = (input ?? '').trim().runes.length;
  return n < 2 || n > 150 ? 'Құрылғы атауы 2–150 таңбадан тұруы керек.' : null;
}

String? validateProblem(String? input) {
  final n = (input ?? '').trim().runes.length;
  return n < 5 || n > 1000 ? 'Ақауды 5–1000 таңбамен сипаттаңыз.' : null;
}

String? validateDate(
  DateTime? date, {
  DateTime? original,
  DateTime? now,
  bool editing = false,
}) {
  if (date == null)
    return editing && original == null ? null : 'Әкелу күнін таңдаңыз.';
  if (original != null && isoDay(date) == isoDay(original)) return null;
  return dayOf(date).isBefore(dayOf(now ?? DateTime.now()))
      ? 'Бүгінгі немесе кейінгі күнді таңдаңыз.'
      : null;
}

List<RepairRequest> selectRequests(
  Iterable<RepairRequest> requests, {
  String query = '',
  RequestSort sort = RequestSort.newest,
}) {
  final q = query.trim().toLowerCase();
  final result = requests
      .where(
        (r) => [
          r.device,
          r.number,
          r.problem,
        ].any((s) => s.toLowerCase().contains(q)),
      )
      .toList();
  result.sort((a, b) {
    if (sort == RequestSort.device) {
      final comparison = a.device.toLowerCase().compareTo(
            b.device.toLowerCase(),
          );
      if (comparison != 0) return comparison;
    }
    final comparison = b.created.compareTo(a.created);
    return comparison != 0 ? comparison : b.id.compareTo(a.id);
  });
  return result;
}

List<RepairRequest> demoRequests(DateTime now) => [
      RepairRequest(
        id: 103,
        device: 'Lenovo IdeaPad 5',
        problem: 'Қуаттағыш қосылғанда батарея зарядталмайды.',
        status: 'Жаңа',
        created: now,
        bringDate: dayOf(now).add(const Duration(days: 2)),
      ),
      RepairRequest(
        id: 102,
        device: 'Samsung Galaxy A54',
        problem: 'Экранның төменгі бөлігі басқанды сезбейді.',
        status: 'Жөнделуде',
        created: now.subtract(const Duration(days: 3)),
        bringDate: now.subtract(const Duration(days: 2)),
        price: 18500,
      ),
      RepairRequest(
        id: 101,
        device: 'Canon PIXMA G3411',
        problem: 'Қағазды тарту механизмі тұрып қалады.',
        status: 'Дайын',
        created: now.subtract(const Duration(days: 7)),
        bringDate: now.subtract(const Duration(days: 5)),
        price: 9500,
      ),
    ];
