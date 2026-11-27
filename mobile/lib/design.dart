import 'package:flutter/material.dart';

import 'request.dart';

const ink = Color(0xFF152E34),
    teal = Color(0xFF096D60),
    mint = Color(0xFFB8F3BF);
const muted = Color(0xFF536765),
    paper = Color(0xFFF5F7F4),
    edge = Color(0xFFD8E2DA);
const panel = BoxDecoration(
  color: Colors.white,
  borderRadius: BorderRadius.all(Radius.circular(18)),
  border: Border.fromBorderSide(BorderSide(color: edge)),
);
const headline = TextStyle(
  fontSize: 31,
  height: 1.15,
  fontWeight: FontWeight.w800,
  letterSpacing: -1.2,
  color: ink,
);
const sectionTitle = TextStyle(
  fontSize: 18,
  fontWeight: FontWeight.w700,
  color: ink,
);
const meta = TextStyle(fontSize: 13, color: muted, height: 1.45);
ThemeData repairTheme() => ThemeData(
  useMaterial3: true,
  scaffoldBackgroundColor: paper,
  colorScheme: ColorScheme.fromSeed(seedColor: teal).copyWith(
    primary: teal,
    onPrimary: Colors.white,
    surface: Colors.white,
    onSurface: ink,
    outline: edge,
  ),
  appBarTheme: const AppBarTheme(
    backgroundColor: paper,
    foregroundColor: ink,
    surfaceTintColor: Colors.transparent,
  ),
  filledButtonTheme: FilledButtonThemeData(
    style: FilledButton.styleFrom(
      minimumSize: const Size(0, 48),
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(13)),
    ),
  ),
  inputDecorationTheme: InputDecorationTheme(
    filled: true,
    fillColor: Colors.white,
    border: OutlineInputBorder(borderRadius: BorderRadius.circular(13)),
    enabledBorder: OutlineInputBorder(
      borderRadius: BorderRadius.circular(13),
      borderSide: const BorderSide(color: edge),
    ),
  ),
  navigationBarTheme: const NavigationBarThemeData(
    backgroundColor: Colors.white,
    indicatorColor: Color(0xFFDAF1E2),
    height: 70,
    surfaceTintColor: Colors.transparent,
  ),
);

class PageBody extends StatelessWidget {
  const PageBody({super.key, required this.children});
  final List<Widget> children;
  @override
  Widget build(BuildContext context) => SafeArea(
    top: false,
    child: Align(
      alignment: Alignment.topCenter,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 620),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(20, 12, 20, 28),
          children: children,
        ),
      ),
    ),
  );
}

class Mark extends StatelessWidget {
  const Mark({super.key, this.large = false});
  final bool large;
  @override
  Widget build(BuildContext context) => Container(
    width: large ? 54 : 33,
    height: large ? 54 : 33,
    decoration: BoxDecoration(
      color: ink,
      borderRadius: BorderRadius.circular(large ? 17 : 10),
    ),
    child: Icon(Icons.handyman_outlined, color: mint, size: large ? 28 : 19),
  );
}

IconData deviceIcon(String name) {
  final s = name.toLowerCase();
  if (s.contains('canon') || s.contains('принтер') || s.contains('epson'))
    return Icons.print_outlined;
  if (s.contains('galaxy') || s.contains('iphone') || s.contains('телефон'))
    return Icons.smartphone_outlined;
  return Icons.devices_outlined;
}

class StatusLabel extends StatelessWidget {
  const StatusLabel(this.item, {super.key});
  final RepairRequest item;
  @override
  Widget build(BuildContext context) {
    final (bg, fg) = item.editable
        ? (const Color(0xFFE1ECFC), const Color(0xFF28589A))
        : item.complete
        ? (const Color(0xFFDBF3E1), const Color(0xFF21613F))
        : (const Color(0xFFFFECCA), const Color(0xFF80520A));
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(20),
      ),
      child: Text(
        item.status,
        style: TextStyle(fontSize: 12, color: fg, fontWeight: FontWeight.w700),
      ),
    );
  }
}

class RequestCard extends StatelessWidget {
  const RequestCard(this.item, this.open, {super.key});
  final RepairRequest item;
  final VoidCallback open;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 10),
    child: Material(
      color: Colors.white,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: const BorderSide(color: edge),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onTap: open,
        child: Padding(
          padding: const EdgeInsets.all(15),
          child: Row(
            children: [
              Container(
                width: 43,
                height: 46,
                decoration: BoxDecoration(
                  color: paper,
                  borderRadius: BorderRadius.circular(11),
                ),
                child: Icon(deviceIcon(item.device), color: teal),
              ),
              const SizedBox(width: 13),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      item.number,
                      style: meta.copyWith(fontSize: 11, letterSpacing: .8),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      item.device,
                      style: const TextStyle(
                        color: ink,
                        fontWeight: FontWeight.w700,
                        fontSize: 16,
                      ),
                    ),
                    const SizedBox(height: 7),
                    StatusLabel(item),
                  ],
                ),
              ),
              const Icon(Icons.chevron_right, size: 20, color: muted),
            ],
          ),
        ),
      ),
    ),
  );
}

class EmptyList extends StatelessWidget {
  const EmptyList(this.message, {super.key});
  final String message;
  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(24),
    decoration: panel,
    child: Text(message, style: meta, textAlign: TextAlign.center),
  );
}

void feedback(BuildContext context, String message) {
  final m = ScaffoldMessenger.of(context);
  m.hideCurrentSnackBar();
  m.showSnackBar(SnackBar(content: Text(message)));
}
