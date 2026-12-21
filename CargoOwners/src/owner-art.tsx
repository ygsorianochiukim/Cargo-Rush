import Svg, { Circle, G, Image, Path, Rect } from 'react-native-svg';

const menuPaths = {
  Trips: 'M3 17H2V5h12v12H8m6-9h4l4 5v4h-2m-4 0h-2M8 17a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0ZM20.5 17a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0ZM14 13h8',
  History: 'M3 5v5h5M3 10a9 9 0 1 1 1 7M12 7v5l3 2',
  Billing: 'M5 21V3h14v18l-3-2-4 2-4-2-3 2ZM9 8h6M9 12h6M9 16h3',
  GPS: 'M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0ZM15 10a3 3 0 1 1-6 0 3 3 0 1 1 6 0Z',
  Settings: 'M3 6h3m4 0h11M3 12h11m4 0h3M3 18h3m4 0h11M10 6a2 2 0 1 1-4 0 2 2 0 1 1 4 0ZM18 12a2 2 0 1 1-4 0 2 2 0 1 1 4 0ZM10 18a2 2 0 1 1-4 0 2 2 0 1 1 4 0Z',
};

export function MenuIcon({ name, color }: { name: keyof typeof menuPaths; color: string }) {
  return <Svg width={23} height={23} viewBox="0 0 24 24" accessible={false}>
    <Path d={menuPaths[name]} fill="none" stroke={color} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round" />
  </Svg>;
}

export function FleetIllustration() {
  return (
    <Svg width="100%" height="100%" viewBox="0 0 360 136" accessible={false}>
      <Circle cx="243" cy="54" r="35" fill="#ffe2ac" />
      <Path fill="#fff" d="M44 43a10 10 0 0 1 11-10 16 16 0 0 1 31 1 9 9 0 0 1 11 9zM267 34a7 7 0 0 1 8-6 11 11 0 0 1 21 0 8 8 0 0 1 10 6z" />
      <Path fill="#d4e6fa" d="M8 105L68 62Q76 56 86 61L111 75L158 35Q164 30 173 36L229 78L269 54Q276 49 285 56L352 105Z" />
      <Path fill="#accff3" d="M13 106L107 66L144 87L196 58L258 90L310 71L347 106Z" />
      <Path fill="#87b6e2" d="M12 109Q68 76 133 98L240 88Q296 76 348 109Z" />
      {[[37, 83], [54, 65], [75, 86], [285, 80], [304, 63], [323, 84]].map(([x, y]) => (
        <G key={x} transform={`translate(${x} ${y}) scale(${(110 - y) / 40})`} fill="#568bbd">
          <Path d="M0 0L-9 18H-5L-13 33H-2V40H2V33H13L5 18H9Z" />
        </G>
      ))}
      <Rect x="12" y="109" width="336" height="4" rx="2" fill="#7099c3" />
      <Rect x="55" y="118" width="250" height="3" rx="1.5" fill="#c7def5" />
      <Rect x="79" y="97" width="191" height="7" rx="2" fill="#152e4c" />
      <Rect x="80" y="41" width="130" height="56" rx="4" fill="white" stroke="#9ebfe1" strokeWidth="1.5" />
      <Path fill="#e2effc" d="M81 43H88V94H81zM202 43H209V94H202z" />
      <Image href={require('../assets/logo-mark.png')} x="120" y="52" width="50" height="32" />
      <Path fill="#166aca" d="M215 97V52Q215 47 220 47H242Q249 47 252 55L264 78L271 82V99H258L251 92H236L229 99H215Z" />
      <Path fill="#164473" d="M225 55H246L257 76H225Z" />
      <Path fill="#8fcafa" d="M227 57H243L231 74H227ZM247 60L254 74H238Z" />
      <Rect x="225" y="80" width="8" height="2.5" rx="1" fill="#fff" />
      <Rect x="264" y="87" width="7" height="5" rx="1" fill="#ffdb8c" />
      <Rect x="260" y="97" width="14" height="6" rx="2" fill="#153c6b" />
      <Rect x="80" y="91" width="130" height="5" fill="#2365ad" />
      <Rect x="80" y="91" width="8" height="5" fill="#dd482e" />
      {[103, 128, 244].map(x => (
        <G key={x}>
          <Circle cx={x} cy="100" r="11" fill="#152e4c" />
          <Circle cx={x} cy="100" r="6" fill="#dbeafb" />
          <Circle cx={x} cy="100" r="3" fill="#668ab2" />
        </G>
      ))}
    </Svg>
  );
}

export function FieldIcon({ name, color }: { name: 'user' | 'lock' | 'show' | 'hide'; color: string }) {
  const paths = {
    user: 'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM4 21a8 6 0 0 1 16 0',
    lock: 'M7 10V7a5 5 0 0 1 10 0v3M6 10h12q2 0 2 2v7q0 2-2 2H6q-2 0-2-2v-7q0-2 2-2ZM12 14v3',
    show: 'M2 12Q12-4 22 12Q12 28 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
    hide: 'M3 3L21 21M9 5Q16 3 22 12L19 16M6 7L2 12Q9 23 17 17M10 10a3 3 0 0 0 4 4',
  };
  return <Svg width={21} height={21} viewBox="0 0 24 24" accessible={false}>
    <Path d={paths[name]} fill="none" stroke={color} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round" />
  </Svg>;
}
